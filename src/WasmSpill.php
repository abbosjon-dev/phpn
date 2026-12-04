<?php

declare(strict_types=1);

namespace Phpn;

/**
 * WebAssembly GC support without ASYNCIFY: prepares a linked .wasm for Binaryen's `--spill-pointers` pass.
 *
 * phpn's collector scans the C stack (linear memory) conservatively, but WebAssembly locals and operand-stack
 * values are invisible there. `wasm-opt --spill-pointers` stores every i32 local (a pointer in wasm32) that is
 * live across a call into the function's frame on the C stack before the call, so a stack scan sees it.
 * It has two blind spots, which this rewriter turns into i32 locals it does see:
 *
 *  - i64 locals: phpn values (struct Value) keep their pointer in a 64-bit union, which LLVM often holds in an
 *    i64 local. Every i64 local of a function that makes calls gets an i32 "shadow" with its low half (the
 *    pointer, little-endian), set right after each local.set/tee and read (dropped) right before each
 *    local.get, so the shadow is live exactly where the i64 local is.
 *  - values held on the operand stack across a call (e.g. `f(g(), h())`, where g's result waits on the stack
 *    while h runs): the value is copied into a fresh local (local.tee) and read again after the call.
 *
 * It also names the stack pointer global "__stack_pointer" (name section), which --spill-pointers needs to find
 * it in an optimized, stripped binary. The optimizer run after --spill-pointers removes the dummy reads.
 */
final class WasmSpill
{
    private const I32 = 0x7F;
    private const I64 = 0x7E;
    private const F32 = 0x7D;
    private const F64 = 0x7C;
    private const REF = 0x70;

    private string $b;
    private int $p;
    /** @var list<array{list<int>, list<int>}> function types: [params, results] */
    private array $types = [];
    /** @var list<int> type index of every function (imports first) */
    private array $funcTypes = [];
    /** @var list<int> value type of every global (imports first) */
    private array $globalTypes = [];
    /** @var list<int> type index of every exception tag */
    private array $tagTypes = [];

    /** @param string $wasm module bytes; returns the rewritten module */
    public static function prepare(string $wasm): string
    {
        return (new self())->run($wasm);
    }

    private function run(string $wasm): string
    {
        if (substr($wasm, 0, 8) !== "\0asm\x01\0\0\0") {
            throw new \RuntimeException('not a WebAssembly module');
        }
        $this->b = $wasm;
        $this->p = 8;
        $sections = [];
        while ($this->p < strlen($wasm)) {
            $id = ord($wasm[$this->p++]);
            $size = $this->u32();
            $sections[] = [$id, substr($wasm, $this->p, $size)];
            $this->p += $size;
        }
        $mutableI32 = [];  // defined mutable i32 globals (stack pointer candidates)
        $nameSection = null;
        foreach ($sections as $si => [$id, $body]) {
            $this->b = $body;
            $this->p = 0;
            if ($id === 1) {
                for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                    if (ord($body[$this->p++]) !== 0x60) {
                        throw new \RuntimeException('unsupported type section entry');
                    }
                    $params = $results = [];
                    for ($k = $this->u32(), $j = 0; $j < $k; $j++) {
                        $params[] = $this->valType();
                    }
                    for ($k = $this->u32(), $j = 0; $j < $k; $j++) {
                        $results[] = $this->valType();
                    }
                    $this->types[] = [$params, $results];
                }
            } elseif ($id === 2) {
                for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                    $this->p += $this->u32();
                    $this->p += $this->u32();
                    $kind = ord($body[$this->p++]);
                    if ($kind === 0) {
                        $this->funcTypes[] = $this->u32();
                    } elseif ($kind === 1) {
                        $this->p++;
                        $this->limits();
                    } elseif ($kind === 2) {
                        $this->limits();
                    } elseif ($kind === 3) {
                        $this->globalTypes[] = $this->valType();
                        $this->p++;
                    } elseif ($kind === 4) {
                        $this->p++;
                        $this->tagTypes[] = $this->u32();
                    } else {
                        throw new \RuntimeException("unsupported import kind $kind");
                    }
                }
            } elseif ($id === 3) {
                for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                    $this->funcTypes[] = $this->u32();
                }
            } elseif ($id === 6) {
                for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                    $t = $this->valType();
                    $mut = ord($body[$this->p++]);
                    if ($t === self::I32 && $mut === 1) {
                        $mutableI32[count($this->globalTypes)] = true;
                    }
                    $this->globalTypes[] = $t;
                    $this->skipConstExpr();
                }
            } elseif ($id === 13) {
                for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                    $this->p++;
                    $this->tagTypes[] = $this->u32();
                }
            } elseif ($id === 0) {
                $len = $this->u32();
                if (substr($body, $this->p, $len) === 'name') {
                    $nameSection = $si;
                }
            }
        }

        $globalSets = [];
        foreach ($sections as $si => [$id, $body]) {
            if ($id === 10) {
                $sections[$si][1] = $this->rewriteCode($body, $globalSets);
            }
        }
        // the stack pointer: the defined mutable i32 global written most often (by every function with a frame)
        arsort($globalSets);
        $sp = null;
        foreach ($globalSets as $g => $_) {
            if (isset($mutableI32[$g])) {
                $sp = $g;
                break;
            }
        }
        if ($sp === null) {
            throw new \RuntimeException('stack pointer global not found');
        }
        $name = '__stack_pointer';
        $globalNames = chr(7) . self::vec(self::leb(1) . self::leb($sp) . self::leb(strlen($name)) . $name);
        if ($nameSection === null) {
            $sections[] = [0, self::leb(4) . 'name' . $globalNames];
        } else {
            // keep the other subsections (function names of debug builds), replace the global names
            $this->b = $body = $sections[$nameSection][1];
            $this->p = 0;
            $this->p += $this->u32();
            $subs = [];
            while ($this->p < strlen($body)) {
                $sid = ord($body[$this->p++]);
                $len = $this->u32();
                $subs[$sid] = substr($body, $this->p, $len);
                $this->p += $len;
            }
            $content = self::leb(4) . 'name';
            $done = false;
            ksort($subs);
            foreach ($subs as $sid => $sub) {
                if ($sid >= 7 && !$done) {
                    $content .= $globalNames;
                    $done = true;
                }
                if ($sid !== 7) {
                    $content .= chr($sid) . self::vec($sub);
                }
            }
            $sections[$nameSection][1] = $done ? $content : $content . $globalNames;
        }
        $out = "\0asm\x01\0\0\0";
        foreach ($sections as [$id, $body]) {
            $out .= chr($id) . self::vec($body);
        }
        return $out;
    }

    private function rewriteCode(string $body, array &$globalSets): string
    {
        $this->b = $body;
        $this->p = 0;
        $n = $this->u32();
        $nImported = count($this->funcTypes) - $n;
        $out = self::leb($n);
        for ($f = 0; $f < $n; $f++) {
            $size = $this->u32();
            $start = $this->p;
            $end = $start + $size;
            [$params, $results] = $this->types[$this->funcTypes[$nImported + $f]] ?? throw new \RuntimeException('function type out of range');
            $localTypes = $params;
            $nDecl = $this->u32();
            $declStart = $this->p;
            for ($i = 0; $i < $nDecl; $i++) {
                $c = $this->u32();
                $t = $this->valType();
                if ($c > 0) {
                    array_push($localTypes, ...array_fill(0, $c, $t));
                }
            }
            $declEnd = $this->p;
            $ins = $this->decode($end, $globalSets);
            $hasCall = false;
            foreach ($ins as [$op]) {
                if ($op >= 0x10 && $op <= 0x14) {
                    $hasCall = true;
                    break;
                }
            }
            if (!$hasCall) {
                $out .= self::leb($size) . substr($body, $start, $size);
                $this->p = $end;
                continue;
            }
            // values held on the operand stack across a call: [end offset of producer => local], [call end => locals]
            $newLocals = [];
            [$teeAfter, $readAfter] = $this->heldValues($ins, $results, $localTypes, $newLocals);
            $nLocals = count($localTypes) + count($newLocals);
            $allTypes = array_merge($localTypes, $newLocals);
            $shadow = [];
            foreach ($allTypes as $i => $t) {
                if ($t === self::I64) {
                    $shadow[$i] = $nLocals + count($shadow);
                }
            }
            $code = '';
            foreach ($shadow as $i => $s) {
                if ($i < count($params)) {
                    $code .= "\x20" . self::leb($i) . "\xA7\x21" . self::leb($s);
                }
            }
            $set = function (int $op, int $idx) use ($shadow): string {
                $l = self::leb($idx);
                if (!isset($shadow[$idx])) {
                    return chr($op) . $l;
                }
                $s = self::leb($shadow[$idx]);
                return $op === 0x20 ? "\x20$s\x1A\x20$l" : chr($op) . $l . "\x20$l\xA7\x21$s";
            };
            foreach ($ins as [$op, $at, $iend]) {
                if ($op >= 0x20 && $op <= 0x22) {
                    $code .= $set($op, $this->peekU32($at + 1));
                } else {
                    $code .= substr($body, $at, $iend - $at);
                }
                foreach ($readAfter[$iend] ?? [] as $l) {
                    $code .= $set(0x20, $l) . "\x1A";
                }
                if (isset($teeAfter[$iend])) {
                    $code .= $set(0x22, $teeAfter[$iend]);
                }
            }
            $groups = substr($body, $declStart, $declEnd - $declStart);
            $nGroups = $nDecl;
            foreach (array_merge($newLocals, array_fill(0, count($shadow), self::I32)) as $t) {
                $groups .= "\x01" . chr($t);
                $nGroups++;
            }
            $fn = self::leb($nGroups) . $groups . $code;
            $out .= self::vec($fn);
            $this->p = $end;
        }
        return $out;
    }

    /**
     * Simulates the operand stack of a function: an i32/i64 value that is still on the stack (below the call's
     * arguments, in this block or an enclosing one) when a call runs gets a local.tee right after the instruction
     * that produced it, and a read of that local right after the call.
     * @param list<array{int, int, int}> $ins [opcode, offset, end offset]
     * @param list<int> $localTypes
     * @param list<int> $newLocals types of the locals added (after the function's own)
     * @return array{array<int, int>, array<int, list<int>>}
     */
    private function heldValues(array $ins, array $results, array $localTypes, array &$newLocals): array
    {
        $firstNew = count($localTypes);
        $teeAfter = [];
        $readAfter = [];
        // frames: [entries: list<[type, producer end|null]>, result types, unreachable, params]
        $frames = [[[], $results, false, []]];
        $top = 0;
        $holdLocal = function (int $prodEnd, int $type) use (&$teeAfter, &$newLocals, $firstNew): int {
            if (!isset($teeAfter[$prodEnd])) {
                $teeAfter[$prodEnd] = $firstNew + count($newLocals);
                $newLocals[] = $type;
            }
            return $teeAfter[$prodEnd];
        };
        foreach ($ins as [$op, $at, $end]) {
            $fr = &$frames[$top];
            $dead = $fr[2];
            // structure first: it is tracked in unreachable code too
            if ($op === 0x02 || $op === 0x03 || $op === 0x04 || $op === 0x06) {
                [$bp, $br] = $this->blockSig($at + 1);
                if (!$dead) {
                    if ($op === 0x04) {
                        array_pop($fr[0]);
                    }
                    array_splice($fr[0], count($fr[0]) - count($bp));
                }
                $frames[++$top] = [array_map(fn ($t) => [$t, null], $bp), $br, $dead, $bp];
                unset($fr);
                continue;
            }
            if ($op === 0x05 || $op === 0x07 || $op === 0x19) { // else, catch, catch_all
                $parentDead = $top > 0 && $frames[$top - 1][2];
                $entries = $op === 0x05 ? $fr[3] : ($op === 0x07 ? $this->types[$this->tagTypes[$this->peekU32($at + 1)]][0] : []);
                $fr = [array_map(fn ($t) => [$t, null], $entries), $fr[1], $parentDead, $fr[3]];
                unset($fr);
                continue;
            }
            if ($op === 0x0B || $op === 0x18) { // end, delegate
                if ($top === 0) {
                    break;
                }
                $res = $fr[1];
                unset($fr);
                unset($frames[$top--]);
                if (!$frames[$top][2]) {
                    foreach ($res as $t) {
                        $frames[$top][0][] = [$t, $end];
                    }
                }
                continue;
            }
            if ($dead) {
                unset($fr);
                continue;
            }
            [$pop, $push] = $op === 0x20 || $op === 0x22
                ? [$op === 0x22 ? 1 : 0, [$localTypes[$this->peekU32($at + 1)]]]
                : $this->effect($op, $at, $fr[0]);
            if ($op >= 0x10 && $op <= 0x14) {
                // everything below the arguments is held across the call
                $keep = count($fr[0]) - $pop;
                for ($d = 0; $d <= $top; $d++) {
                    $entries = $frames[$d][0];
                    $limit = $d === $top ? $keep : count($entries);
                    for ($k = 0; $k < $limit; $k++) {
                        [$t, $prod] = $entries[$k];
                        if ($prod !== null && ($t === self::I32 || $t === self::I64)) {
                            $l = $holdLocal($prod, $t);
                            if (!in_array($l, $readAfter[$end] ?? [], true)) {
                                $readAfter[$end][] = $l;
                            }
                        }
                    }
                }
            }
            if ($pop > count($fr[0])) {
                throw new \RuntimeException(sprintf('operand stack underflow at 0x%X', $at));
            }
            array_splice($fr[0], count($fr[0]) - $pop);
            if ($push === false) {
                $fr[2] = true; // br, return, unreachable, throw: the rest of the block is not reached
                $fr[0] = [];
            } else {
                foreach ($push as $t) {
                    $fr[0][] = [$t, $op === 0x41 || $op === 0x42 ? null : $end];
                }
            }
            unset($fr);
        }
        return [$teeAfter, $readAfter];
    }

    /**
     * Stack effect of an instruction: [values popped, list of types pushed | false = the rest is unreachable].
     * @param list<array{int, ?int}> $stack
     * @return array{int, list<int>|false}
     */
    private function effect(int $op, int $at, array $stack): array
    {
        if ($op >= 0x45 && $op <= 0xC4) {
            $unary = in_array($op, [0x45, 0x50, 0x67, 0x68, 0x69, 0x79, 0x7A, 0x7B], true)
                || ($op >= 0x8B && $op <= 0x91) || ($op >= 0x99 && $op <= 0x9F) || $op >= 0xA7;
            $t = match (true) {
                $op <= 0x78 => self::I32,          // tests, comparisons, i32 arithmetic
                $op <= 0x8A => self::I64,
                $op <= 0x98 => self::F32,
                $op <= 0xA6 => self::F64,
                $op <= 0xAB => self::I32,          // wrap, trunc
                $op <= 0xB1 => self::I64,          // extend, trunc
                $op <= 0xB6 => self::F32,
                $op <= 0xBB => self::F64,
                $op === 0xBC => self::I32,
                $op === 0xBD => self::I64,
                $op === 0xBE => self::F32,
                $op === 0xBF => self::F64,
                $op <= 0xC1 => self::I32,
                default => self::I64,
            };
            return [$unary ? 1 : 2, [$t]];
        }
        if ($op >= 0x28 && $op <= 0x35) {
            $t = match (true) {
                $op === 0x28, $op >= 0x2C && $op <= 0x2F => self::I32,
                $op === 0x2A => self::F32,
                $op === 0x2B => self::F64,
                default => self::I64,
            };
            return [1, [$t]];
        }
        if ($op >= 0x36 && $op <= 0x3E) {
            return [2, []];
        }
        switch ($op) {
            case 0x00: case 0x0C: case 0x0E: case 0x0F: case 0x08: case 0x09: case 0x12: case 0x13:
                return [0, false];
            case 0x01:
                return [0, []];
            case 0x0D:
                return [1, []];
            case 0x10:
                [$pa, $re] = $this->types[$this->funcTypes[$this->peekU32($at + 1)]];
                return [count($pa), $re];
            case 0x11:
                [$pa, $re] = $this->types[$this->peekU32($at + 1)];
                return [count($pa) + 1, $re];
            case 0x1A:
                return [1, []];
            case 0x1B: case 0x1C:
                return [3, [$stack[count($stack) - 2][0] ?? self::I32]];
            case 0x21:
                return [1, []];
            case 0x23:
                return [0, [$this->globalTypes[$this->peekU32($at + 1)]]];
            case 0x24:
                return [1, []];
            case 0x25:
                return [1, [self::REF]];
            case 0x26:
                return [2, []];
            case 0x3F:
                return [0, [self::I32]];
            case 0x40:
                return [1, [self::I32]];
            case 0x41:
                return [0, [self::I32]];
            case 0x42:
                return [0, [self::I64]];
            case 0x43:
                return [0, [self::F32]];
            case 0x44:
                return [0, [self::F64]];
            case 0xD0: case 0xD2:
                return [0, [self::REF]];
            case 0xD1:
                return [1, [self::I32]];
            case 0xFC:
                $sub = $this->peekU32($at + 1);
                return match (true) {
                    $sub <= 3 => [1, [self::I32]],
                    $sub <= 7 => [1, [self::I64]],
                    $sub === 9, $sub === 13 => [0, []],
                    $sub === 15 => [2, [self::I32]],
                    $sub === 16 => [0, [self::I32]],
                    default => [3, []],
                };
        }
        throw new \RuntimeException(sprintf('unsupported instruction 0x%02X', $op));
    }

    /** decodes the instructions from $this->p to $end: list of [opcode, offset, end offset]; counts global.set */
    private function decode(int $end, array &$globalSets): array
    {
        $b = $this->b;
        $ins = [];
        while ($this->p < $end) {
            $at = $this->p;
            $op = ord($b[$this->p++]);
            if ($op >= 0x45 && $op <= 0xC4) {
                $ins[] = [$op, $at, $this->p];
                continue; // numeric, no immediates
            }
            switch ($op) {
                case 0x00: case 0x01: case 0x05: case 0x0B: case 0x0F: case 0x1A: case 0x1B: case 0x19: case 0xD1:
                    break;
                case 0x02: case 0x03: case 0x04: case 0x06:
                    $this->blockType();
                    break;
                case 0x24:
                    $g = $this->u32();
                    $globalSets[$g] = ($globalSets[$g] ?? 0) + 1;
                    break;
                case 0x07: case 0x08: case 0x09: case 0x18: case 0x0C: case 0x0D: case 0x10: case 0x12: case 0xD2:
                case 0x20: case 0x21: case 0x22: case 0x23: case 0x25: case 0x26: case 0x3F: case 0x40:
                    $this->u32();
                    break;
                case 0x0E:
                    for ($n = $this->u32() + 1, $i = 0; $i < $n; $i++) {
                        $this->u32();
                    }
                    break;
                case 0x11: case 0x13:
                    $this->u32();
                    $this->u32();
                    break;
                case 0x1C:
                    for ($n = $this->u32(), $i = 0; $i < $n; $i++) {
                        $this->valType();
                    }
                    break;
                case 0x41: case 0x42:
                    $this->sleb();
                    break;
                case 0x43:
                    $this->p += 4;
                    break;
                case 0x44:
                    $this->p += 8;
                    break;
                case 0xD0:
                    $this->p++;
                    break;
                case 0xFC:
                    $sub = $this->u32();
                    if ($sub <= 7) {
                        break;
                    }
                    if (in_array($sub, [8, 10, 12, 14], true)) {
                        $this->u32();
                        $this->u32();
                    } elseif ($sub <= 17) {
                        $this->u32();
                    } else {
                        throw new \RuntimeException(sprintf('unsupported instruction 0xFC %d', $sub));
                    }
                    break;
                default:
                    if ($op >= 0x28 && $op <= 0x3E) {
                        $align = $this->u32();
                        if ($align & 0x40) {
                            $this->u32();
                        }
                        $this->u32();
                        break;
                    }
                    throw new \RuntimeException(sprintf('unsupported instruction 0x%02X', $op));
            }
            $ins[] = [$op, $at, $this->p];
        }
        return $ins;
    }

    /** block type at $at: [param types, result types] */
    private function blockSig(int $at): array
    {
        $c = ord($this->b[$at]);
        if ($c === 0x40) {
            return [[], []];
        }
        if ($c >= 0x6F && $c <= 0x7F) {
            return [[], [$c]];
        }
        $save = $this->p;
        $this->p = $at;
        $r = 0;
        $s = 0;
        do {
            $c = ord($this->b[$this->p++]);
            $r |= ($c & 0x7F) << $s;
            $s += 7;
        } while ($c & 0x80);
        $this->p = $save;
        return $this->types[$r] ?? throw new \RuntimeException('block type out of range');
    }

    private function blockType(): void
    {
        $c = ord($this->b[$this->p]);
        if ($c === 0x40 || ($c >= 0x6F && $c <= 0x7F)) {
            $this->p++;
            return;
        }
        $this->sleb();
    }

    private function valType(): int
    {
        $t = ord($this->b[$this->p++]);
        if ($t < 0x6F || $t > 0x7F) {
            throw new \RuntimeException(sprintf('unsupported value type 0x%02X', $t));
        }
        return $t;
    }

    private function limits(): void
    {
        $flags = ord($this->b[$this->p++]);
        $this->u32();
        if ($flags & 1) {
            $this->u32();
        }
    }

    private function skipConstExpr(): void
    {
        // a constant expression: one instruction then end (global.get, i32.const …)
        $op = ord($this->b[$this->p++]);
        match ($op) {
            0x41, 0x42 => $this->sleb(),
            0x43 => $this->p += 4,
            0x44 => $this->p += 8,
            0x23, 0xD2 => $this->u32(),
            0xD0 => $this->p++,
            default => throw new \RuntimeException(sprintf('unsupported global initializer 0x%02X', $op)),
        };
        if (ord($this->b[$this->p++]) !== 0x0B) {
            throw new \RuntimeException('unsupported global initializer');
        }
    }

    private function u32(): int
    {
        $r = 0;
        $s = 0;
        do {
            $c = ord($this->b[$this->p++]);
            $r |= ($c & 0x7F) << $s;
            $s += 7;
        } while ($c & 0x80);
        return $r;
    }

    private function sleb(): void
    {
        while (ord($this->b[$this->p++]) & 0x80);
    }

    private function peekU32(int $at): int
    {
        $save = $this->p;
        $this->p = $at;
        $r = $this->u32();
        $this->p = $save;
        return $r;
    }

    private static function vec(string $bytes): string
    {
        return self::leb(strlen($bytes)) . $bytes;
    }

    private static function leb(int $v): string
    {
        $s = '';
        do {
            $c = $v & 0x7F;
            $v >>= 7;
            $s .= chr($v ? $c | 0x80 : $c);
        } while ($v);
        return $s;
    }
}
