# Benchmark

How Clarity compares with the other popular PHP template engines, across four rendering shapes. The two object shapes come first, because they are the same content and the same values held two ways — as objects and as nested arrays — so the difference between them is the cost of the access shape and nothing else. Then the heavy page of escapes and loops, and last the only shape whose iteration nests: 200 items each emitting a label and ten inner spans, which makes it the largest render here rather than a baseline. The main README shows one of these at a glance; this page is the comparison in full.

> **Generated — do not edit by hand.** Every figure below comes from a benchmark run's own JSON and is re-rendered from it, so the numbers cannot drift from the data they came from. To update this page, re-run the harness and re-publish; see the `azera-competition` repository.

<!-- view-engine:begin -->
Every engine renders the same template shape, in the same session — a difference between two engines is the engines, a difference between two sections is the work the page does. Compare engines WITHIN a shape; a ranking read across sections ranks the pages, not the engines.

## Objects

What the page renders, and so what these figures are the cost of: two properties, a nested object, a nullable property behind a default, and an array inside an object.

### Time per render — Objects

![Time per render — Objects](images/benchmarks/entities-render-time.svg?v=1c3cee85e6)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Objects

![First render — Objects](images/benchmarks/entities-warm-cost.svg?v=da9cb7b7b8)

The one-off cost of the first request after a deploy, for THIS template: engine boot, the framework’s own wiring, compile, cache write and one render. Each engine’s own runtime classes are loaded before the clock starts, because that cost is once per process and belongs to no page.

### Memory per run — Objects

![Memory per run — Objects](images/benchmarks/entities-memory.svg?v=73d65e9ae1)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Objects

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 6.049 | 0.956 | 0.083 | 0.079 | 0.076 | 0.103 | 2.37 | 2.76 |
| Native | 1.251 | — | 0.105 | 0.100 | 0.096 | 0.128 | 1.64 | 2.15 |
| Plates | 3.020 | — | 0.115 | 0.109 | 0.105 | 0.139 | 1.70 | 2.15 |
| Stempler | 64.622 | 4.252 | 0.121 | 0.115 | 0.110 | 0.144 | 2.46 | 2.88 |
| Latte | 85.105 | 5.807 | 0.250 | 0.238 | 0.226 | 0.301 | 2.91 | 8.33 |
| Blade | 22.041 | 0.602 | 0.267 | 0.258 | 0.242 | 0.317 | 3.03 | 3.43 |
| Twig | 61.612 | 2.096 | 0.418 | 0.402 | 0.379 | 0.493 | 2.99 | 3.60 |

## Objects as arrays

What the page renders, and so what these figures are the cost of: the same content in the same order with the same values held as nested arrays, so access shape is the only difference.

### Time per render — Objects as arrays

![Time per render — Objects as arrays](images/benchmarks/entities-array-render-time.svg?v=9fb5a94883)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Objects as arrays

![First render — Objects as arrays](images/benchmarks/entities-array-warm-cost.svg?v=8f266abd8c)

The one-off cost of the first request after a deploy, for THIS template: engine boot, the framework’s own wiring, compile, cache write and one render. Each engine’s own runtime classes are loaded before the clock starts, because that cost is once per process and belongs to no page.

### Memory per run — Objects as arrays

![Memory per run — Objects as arrays](images/benchmarks/entities-array-memory.svg?v=b334aae0cf)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Objects as arrays

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 5.967 | 0.936 | 0.086 | 0.081 | 0.079 | 0.108 | 2.43 | 3.16 |
| Native | 1.274 | — | 0.107 | 0.102 | 0.097 | 0.129 | 1.69 | 2.15 |
| Plates | 2.713 | — | 0.115 | 0.109 | 0.104 | 0.141 | 1.76 | 2.15 |
| Stempler | 63.032 | 4.289 | 0.124 | 0.119 | 0.112 | 0.149 | 2.51 | 2.93 |
| Latte | 85.114 | 5.799 | 0.253 | 0.241 | 0.227 | 0.303 | 2.97 | 8.40 |
| Blade | 20.727 | 0.599 | 0.271 | 0.261 | 0.243 | 0.325 | 3.09 | 3.48 |
| Twig | 61.626 | 2.029 | 0.357 | 0.346 | 0.326 | 0.417 | 3.04 | 3.66 |

## Mixed

What the page renders, and so what these figures are the cost of: the heavy page: 20 flat variables each read twice (as text and as a data-value attribute) plus 20 rows of six fields each, over 40 flat variable accesses per render and 1440 in total at 200 items, with every value HTML-special so the escape path does real work in both the body and an attribute context.

### Time per render — Mixed

![Time per render — Mixed](images/benchmarks/mixed-render-time.svg?v=a4b14783ea)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Mixed

![First render — Mixed](images/benchmarks/mixed-warm-cost.svg?v=26eaacddb3)

The one-off cost of the first request after a deploy, for THIS template: engine boot, the framework’s own wiring, compile, cache write and one render. Each engine’s own runtime classes are loaded before the clock starts, because that cost is once per process and belongs to no page.

### Memory per run — Mixed

![Memory per run — Mixed](images/benchmarks/mixed-memory.svg?v=9e747d8329)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Mixed

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 25.539 | 1.644 | 0.278 | 0.270 | 0.256 | 0.322 | 2.48 | 3.56 |
| Native | 1.798 | — | 0.316 | 0.307 | 0.289 | 0.362 | 1.73 | 2.79 |
| Stempler | 84.451 | 9.668 | 0.337 | 0.326 | 0.309 | 0.389 | 2.59 | 3.26 |
| Plates | 3.780 | — | 0.352 | 0.341 | 0.320 | 0.405 | 1.80 | 2.65 |
| Latte | 106.018 | 11.290 | 0.463 | 0.445 | 0.419 | 0.539 | 3.02 | 11.15 |
| Blade | 23.055 | 1.032 | 0.568 | 0.555 | 0.513 | 0.658 | 3.13 | 3.44 |
| Twig | 78.290 | 3.795 | 0.636 | 0.615 | 0.582 | 0.734 | 3.09 | 4.68 |

## Nested loops

What the page renders, and so what these figures are the cost of: a layout, an included partial, a loop over 200 items that each emit a filtered label and a nested loop of ten spans — the only shape whose iteration nests, and so the largest render in the set.

### Time per render — Nested loops

![Time per render — Nested loops](images/benchmarks/sample-render-time.svg?v=4668a3540e)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Nested loops

![First render — Nested loops](images/benchmarks/sample-warm-cost.svg?v=938af623b4)

The one-off cost of the first request after a deploy, for THIS template: engine boot, the framework’s own wiring, compile, cache write and one render. Each engine’s own runtime classes are loaded before the clock starts, because that cost is once per process and belongs to no page.

### Memory per run — Nested loops

![Memory per run — Nested loops](images/benchmarks/sample-memory.svg?v=e40be21a87)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Nested loops

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Compile (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 5.224 | 1.226 | 0.354 | 0.344 | 0.325 | 0.406 | 2.35 | 2.74 |
| Native | 1.458 | — | 0.408 | 0.396 | 0.373 | 0.470 | 1.61 | 2.15 |
| Stempler | 58.989 | 4.173 | 0.440 | 0.426 | 0.402 | 0.506 | 2.42 | 2.84 |
| Plates | 2.616 | — | 0.443 | 0.428 | 0.406 | 0.515 | 1.68 | 2.57 |
| Latte | 74.609 | 5.783 | 0.631 | 0.606 | 0.579 | 0.734 | 2.88 | 8.56 |
| Blade | 21.598 | 1.185 | 0.670 | 0.647 | 0.610 | 0.776 | 3.01 | 3.49 |
| Twig | 51.039 | 2.452 | 1.068 | 1.033 | 0.986 | 1.241 | 2.93 | 3.62 |

## What the columns are

- **First render** — the first request after a deploy, in a fresh process per engine: boot, framework wiring, compile, cache write, one render. The template cache is cold.
- **Compile** — the compile alone, in a warm process after one untimed warm-up render, over several genuine compiles of identical content at different paths. Blank for `native` and `plates`, which have no compile step.
- **Mean / Median / Min / p95** — over every individual render across all runs.
- **Retained** — heap still held after a whole run, after a gc pass, in a fresh process.
- **Peak** — the same run's high-water mark, where the first compile's transient allocation lives. Not a second measurement of Retained.

A few percent is a tie, not a win: it is within a single engine's own run-to-run spread.

**Environment** — PHP 8.5.11 · Linux 6.8.0-139-generic · SAPI cli · OPcache (`opcache.enable_cli`): yes · JIT: tracing (buffer 64M) · Clarity template revalidate: 60 s

**Budget** — 10,000 renders × 30 runs, 200 items per render

**Method** — Steady-state timings: the render loop for each (engine, page) cell runs in its own fresh process against a warm cache: one untimed warm-up render, then runs x iterations-per-run timed renders. No order: each (engine, page) cell is measured in its own process, so measurement order cannot affect a cell. The first render was measured as one render in a fresh process with a cold template cache: template compile, cache write and one render. Each engine’s own runtime classes are loaded BEFORE the clock starts, because that cost is once-per-process and page-independent.

**Engines** — Clarity dev-main (v0.8.0-rc.1) · NativeEngine (Azera) dev-main (v0.7.0-4-g888270c+dirty) · Plates 3.6.0 · Blade 12.69.2 · Twig 3.27.0 · Stempler 3.17.2 · Latte 3.1.6

_Measured 2026-12-05T15:41:05+00:00_

The full published report, including the headline page: <https://sailantis.github.io/azera-competition/benchmarks/view-engine.html>
<!-- view-engine:end -->
