#!/usr/bin/env python3
"""Composite images from the screenshots workflow (.github/workflows/screenshots.yml).

Usage: tools/compose-screens.py <in-dir> <out-dir> [--commit SHA]

<in-dir> holds one folder per platform (android, ios, web, linux) with the screenshots of that platform:
gallery-<tab>-<light|dark>.png (tab: basics, inputs, overlays, lists) and tasks.png. Missing platforms or shots
are allowed: their cells show "no screenshot" (a platform whose job failed stays visible in the comparisons).

<out-dir> gets (all PNG):
  <platform>/<shot>.png       every screenshot, scaled to a height of 1000 px
  <platform>.png              per platform strip: the four gallery tabs, light on top, dark below, Tasks on the right
  compare.png                 every platform side by side: gallery Basics (light), Basics (dark) and Tasks
  compare-<shot>.png          one screen, every platform side by side
  index.json                  platforms, shots, the commit and the time, for the docs page and for checks
Needs Pillow.
"""
import argparse
import datetime
import json
import os
import sys

from PIL import Image, ImageDraw, ImageFont

PLATFORMS = [("android", "Android"), ("ios", "iOS"), ("web", "Web"), ("linux", "Linux (headless)")]
TABS = ["basics", "inputs", "overlays", "lists"]
SHOTS = [f"gallery-{t}-{m}" for m in ("light", "dark") for t in TABS] + ["tasks"]
LABELS = {f"gallery-{t}-{m}": f"{t.capitalize()} ({m})" for t in TABS for m in ("light", "dark")}
LABELS["tasks"] = "Tasks"

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BG, FG, MUTED, CARD = (243, 244, 246), (17, 24, 39), (107, 114, 128), (229, 231, 235)
RAW_H = 1000  # height of the scaled single screenshots
CELL_H = 760  # height of a screenshot in the composites
GAP, LABEL_H, TITLE_H = 24, 44, 64


def font(size, bold=False):
    name = "DejaVuSans-Bold.ttf" if bold else "DejaVuSans.ttf"
    for path in (os.path.join(ROOT, "runtime", "web", name), f"/usr/share/fonts/truetype/dejavu/{name}"):
        if os.path.exists(path):
            return ImageFont.truetype(path, size)
    return ImageFont.load_default()


def load(path, height):
    """the screenshot scaled to `height`, or None"""
    try:
        im = Image.open(path)
        im.load()
    except (OSError, ValueError):
        return None
    im = im.convert("RGB")
    w = max(1, round(im.width * height / im.height))
    return im.resize((w, height), Image.LANCZOS)


def placeholder(height, width=None):
    width = width or round(height * 0.46)
    im = Image.new("RGB", (width, height), CARD)
    d = ImageDraw.Draw(im)
    f = font(22)
    text = "no screenshot"
    tw = d.textlength(text, font=f)
    d.text(((width - tw) / 2, height / 2 - 12), text, fill=MUTED, font=f)
    return im


def grid(title, rows, row_labels=None):
    """rows: list of lists of (label, image or None) -> one image with a title and a label under each cell"""
    cells = [[(label, im if im is not None else placeholder(CELL_H)) for label, im in row] for row in rows]
    left = 0
    if row_labels:
        left = max(ImageDraw.Draw(Image.new("RGB", (1, 1))).textlength(t, font=font(26, True)) for t in row_labels) + GAP
    width = int(left + max(sum(im.width for _, im in row) + GAP * (len(row) + 1) for row in cells))
    height = TITLE_H + sum(CELL_H + LABEL_H + GAP for _ in cells) + GAP
    out = Image.new("RGB", (width, height), BG)
    d = ImageDraw.Draw(out)
    d.text((GAP, 16), title, fill=FG, font=font(30, True))
    y = TITLE_H
    f = font(22)
    for r, row in enumerate(cells):
        x = left + GAP
        if row_labels:
            d.text((GAP, y + CELL_H / 2 - 14), row_labels[r], fill=FG, font=font(26, True))
        for label, im in row:
            out.paste(im, (int(x), y))
            d.rectangle([x - 1, y - 1, x + im.width, y + CELL_H], outline=(209, 213, 219))
            tw = d.textlength(label, font=f)
            d.text((x + (im.width - tw) / 2, y + CELL_H + 10), label, fill=MUTED, font=f)
            x += im.width + GAP
        y += CELL_H + LABEL_H + GAP
    return out


def save(im, path):
    im.save(path, optimize=True)
    print(f"wrote {path} ({im.width}x{im.height})")


def main():
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("indir")
    ap.add_argument("outdir")
    ap.add_argument("--commit", default=os.environ.get("GITHUB_SHA", ""))
    args = ap.parse_args()
    os.makedirs(args.outdir, exist_ok=True)

    found = {}  # platform -> {shot: path}
    for key, _ in PLATFORMS:
        shots = {}
        for shot in SHOTS:
            path = os.path.join(args.indir, key, shot + ".png")
            if os.path.exists(path):
                shots[shot] = path
        found[key] = shots

    index = {"commit": args.commit, "time": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
             "platforms": {}}
    for key, name in PLATFORMS:
        shots = found[key]
        index["platforms"][key] = {"name": name, "shots": sorted(shots)}
        if not shots:
            print(f"{key}: no screenshots")
            continue
        os.makedirs(os.path.join(args.outdir, key), exist_ok=True)
        for shot, path in shots.items():
            im = load(path, RAW_H)
            if im is not None:
                save(im, os.path.join(args.outdir, key, shot + ".png"))
        cell = {shot: load(path, CELL_H) for shot, path in shots.items()}
        rows = [[(LABELS[f"gallery-{t}-{m}"], cell.get(f"gallery-{t}-{m}")) for t in TABS] for m in ("light", "dark")]
        rows[0].append(("Tasks", cell.get("tasks")))
        save(grid(f"phpn on {name}: gallery and Tasks examples", rows), os.path.join(args.outdir, key + ".png"))

    if not any(found.values()):
        print("no screenshots at all", file=sys.stderr)
        return 1
    for shot in SHOTS:
        row = [(name, load(found[key][shot], CELL_H) if shot in found[key] else None) for key, name in PLATFORMS]
        save(grid(f"{LABELS[shot]} on every platform", [row]), os.path.join(args.outdir, f"compare-{shot}.png"))
    overview = ["gallery-basics-light", "gallery-basics-dark", "tasks"]
    rows = [[(name, load(found[key][shot], CELL_H) if shot in found[key] else None) for key, name in PLATFORMS]
            for shot in overview]
    save(grid("The same PHP code on every platform", rows, [LABELS[s] for s in overview]),
         os.path.join(args.outdir, "compare.png"))

    with open(os.path.join(args.outdir, "index.json"), "w") as f:
        json.dump(index, f, indent=2)
        f.write("\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
