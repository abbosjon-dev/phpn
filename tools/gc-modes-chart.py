#!/usr/bin/env python3
"""Renders the JSON written by bench/gc_modes.php as a chart (matplotlib).

    python3 tools/gc-modes-chart.py bench/gc_modes.json docs/screenshots/gc-generational.png

Four panels, one group of bars per program and one bar per collector mode: the longest pause, the total GC time
(all pauses), the CPU time of the whole run (user + sys, which includes the write barrier's traps) and the peak RSS.
"""
import json
import sys

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt  # noqa: E402

src = sys.argv[1] if len(sys.argv) > 1 else "bench/gc_modes.json"
out = sys.argv[2] if len(sys.argv) > 2 else "docs/screenshots/gc-generational.png"
data = json.load(open(src))
modes = data["modes"]
programs = list(data["programs"].keys())
colors = {"stw": "#8c8c8c", "incremental": "#4e79a7", "generational": "#f28e2b", "generational+incremental": "#59a14f"}
panels = [
    ("max_pause_ms", "Longest pause (ms)"),
    ("gc_ms", "Total GC pause time (ms)"),
    ("cpu_s", "CPU time, whole run (s)"),
    ("rss_mb", "Peak RSS (MB)"),
]

fig, axes = plt.subplots(2, 2, figsize=(13, 8.5))
width = 0.8 / len(modes)
for ax, (key, title) in zip(axes.flat, panels):
    for m_i, mode in enumerate(modes):
        xs = [p_i + (m_i - (len(modes) - 1) / 2) * width for p_i in range(len(programs))]
        ys = [data["programs"][p][mode][key] for p in programs]
        ax.bar(xs, ys, width, label=mode, color=colors.get(mode))
    ax.set_title(title, fontsize=11)
    ax.set_xticks(range(len(programs)))
    ax.set_xticklabels(programs, rotation=20, fontsize=9)
    ax.grid(axis="y", alpha=0.3)
    ax.set_axisbelow(True)
    for side in ("top", "right"):
        ax.spines[side].set_visible(False)
axes[0][0].legend(fontsize=9, frameon=False)
fig.suptitle(
    "phpn garbage collector modes (median of %d runs; PHPN_GC=…)" % data["runs"], fontsize=13
)
fig.tight_layout()
fig.savefig(out, dpi=110)
print("wrote", out)
