# Benchmark

How Clarity compares with the other popular PHP template engines, across four rendering shapes: a page of scalars, a heavy page of escapes and loops, a page of objects, and the same objects held as nested arrays. The main README shows one of these at a glance; this page is the comparison in full.

> **Generated — do not edit by hand.** Every figure below comes from a benchmark run's own JSON and is re-rendered from it, so the numbers cannot drift from the data they came from. To update this page, re-run the harness and re-publish; see the `azera-competition` repository.

<!-- view-engine:begin -->
Every engine renders the same template shape, in the same session — a difference between two engines is the engines, a difference between two sections is the work the page does. Compare engines WITHIN a shape; a ranking read across sections ranks the pages, not the engines.

## Scalars

What the page renders, and so what these figures are the cost of: a layout, an included partial, a loop over scalars with a filter, and a nested loop inside it.

### Time per render — Scalars

![Time per render — Scalars](images/benchmarks/sample-render-time.svg)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Scalars

![First render — Scalars](images/benchmarks/sample-warm-cost.svg)

The one-off cost of the first request after a deploy: engine boot, template compile, cache write and one render. Measured once per engine, each in its own fresh process; OPcache is on but its CLI segment is per-process, so the engine source is compiled there too.

### Memory per run — Scalars

![Memory per run — Scalars](images/benchmarks/sample-memory.svg)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Scalars

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 25.747 | 0.355 | 0.345 | 0.326 | 0.405 | 2.28 | 2.68 |
| Native | 1.605 | 0.406 | 0.394 | 0.372 | 0.466 | 1.61 | 2.15 |
| Plates | 3.643 | 0.436 | 0.423 | 0.400 | 0.502 | 1.68 | 2.57 |
| Stempler | 58.702 | 0.438 | 0.425 | 0.400 | 0.503 | 2.42 | 2.84 |
| Latte | 85.970 | 0.626 | 0.603 | 0.577 | 0.719 | 2.88 | 8.56 |
| Blade | 39.701 | 0.665 | 0.644 | 0.609 | 0.764 | 3.01 | 3.49 |
| Twig | 65.207 | 1.066 | 1.035 | 0.986 | 1.224 | 2.93 | 3.62 |

## Mixed

What the page renders, and so what these figures are the cost of: the heavy page: 20 flat variables each read twice (as text and as a data-value attribute) plus 20 rows of six fields each, over 40 flat variable accesses per render and 1440 in total at 200 items, with every value HTML-special so the escape path does real work in both the body and an attribute context.

### Time per render — Mixed

![Time per render — Mixed](images/benchmarks/mixed-render-time.svg)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Mixed

![First render — Mixed](images/benchmarks/mixed-warm-cost.svg)

The one-off cost of the first request after a deploy: engine boot, template compile, cache write and one render. Measured once per engine, each in its own fresh process; OPcache is on but its CLI segment is per-process, so the engine source is compiled there too.

### Memory per run — Mixed

![Memory per run — Mixed](images/benchmarks/mixed-memory.svg)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Mixed

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 40.999 | 0.279 | 0.271 | 0.256 | 0.319 | 2.40 | 3.82 |
| Native | 1.720 | 0.313 | 0.305 | 0.289 | 0.355 | 1.73 | 2.79 |
| Stempler | 83.909 | 0.335 | 0.326 | 0.308 | 0.383 | 2.59 | 3.26 |
| Plates | 4.826 | 0.352 | 0.342 | 0.320 | 0.401 | 1.80 | 2.65 |
| Latte | 120.259 | 0.456 | 0.439 | 0.416 | 0.519 | 3.02 | 11.15 |
| Blade | 39.373 | 0.568 | 0.557 | 0.514 | 0.648 | 3.13 | 3.46 |
| Twig | 91.195 | 0.631 | 0.612 | 0.581 | 0.721 | 3.09 | 4.75 |

## Objects

What the page renders, and so what these figures are the cost of: objects instead of scalars: two properties, a nested object, a nullable property behind a default, and an array inside an object.

### Time per render — Objects

![Time per render — Objects](images/benchmarks/entities-render-time.svg)

Dot: median render · caps: fastest observation and p95 · multiplier: median ÷ the fastest median.

### First render — Objects

![First render — Objects](images/benchmarks/entities-warm-cost.svg)

The one-off cost of the first request after a deploy: engine boot, template compile, cache write and one render. Measured once per engine, each in its own fresh process; OPcache is on but its CLI segment is per-process, so the engine source is compiled there too.

### Memory per run — Objects

![Memory per run — Objects](images/benchmarks/entities-memory.svg)

Reads the PHP heap. Left cap: what the engine costs to have loaded, nothing rendered. Dot: what a whole run still holds, after a gc pass — memory_get_usage(false) after a whole run of iterations_per_run renders in a fresh process, gc_collect_cycles() called first. Right cap: the run's high-water mark. Memory probe: a fresh process with opcache.enable_cli=1 but a per-process CLI segment, so engine source is compiled in that process. Every reading is deterministic, so this is not a spread of repeats.

### Results — Objects

Generated from the same rows the charts are drawn from. Rows are ordered by median, fastest first.

| Engine | First render (ms) | Mean (ms) | Median (ms) | Min (ms) | p95 (ms) | Retained (MB) | Peak (MB) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clarity | 26.301 | 0.084 | 0.080 | 0.077 | 0.103 | 2.30 | 2.78 |
| Native | 1.329 | 0.105 | 0.100 | 0.096 | 0.126 | 1.64 | 2.15 |
| Plates | 3.671 | 0.114 | 0.109 | 0.105 | 0.137 | 1.70 | 2.15 |
| Stempler | 66.292 | 0.121 | 0.115 | 0.109 | 0.147 | 2.46 | 2.88 |
| Latte | 100.531 | 0.248 | 0.238 | 0.225 | 0.289 | 2.91 | 8.33 |
| Blade | 38.910 | 0.266 | 0.257 | 0.243 | 0.313 | 3.03 | 3.34 |
| Twig | 67.376 | 0.417 | 0.403 | 0.380 | 0.486 | 2.99 | 3.26 |

## What the columns are

- **First render** — the first request after a deploy, in a fresh process per engine: boot, compile, cache write, one render. The template cache is cold.
- **Mean / Median / Min / p95** — over every individual render across all runs.
- **Retained** — heap still held after a whole run, after a gc pass, in a fresh process.
- **Peak** — the same run's high-water mark, where the first compile's transient allocation lives. Not a second measurement of Retained.

A few percent is a tie, not a win: it is within a single engine's own run-to-run spread.

**Environment** — PHP 8.5.11 · Linux 6.8.0-139-generic · SAPI cli · OPcache (`opcache.enable_cli`): yes · JIT: tracing (buffer 64M) · Clarity template revalidate: 60 s

**Budget** — 10,000 renders × 30 runs, 200 items per render

**Method** — Steady-state timings: the render loop for each (engine, page) cell runs in its own fresh process against a warm cache: one untimed warm-up render, then runs x iterations-per-run timed renders. No order: each (engine, page) cell is measured in its own process, so measurement order cannot affect a cell. The first render was measured as one render in a fresh process with a cold template cache: engine class loading, template compile, cache write and one render.

**Engines** — Clarity dev-main (v0.7.0) · NativeEngine (Azera) dev-main (v0.7.0) · Plates 3.6.0 · Blade 12.69.2 · Twig 3.27.0 · Stempler 3.17.2 · Latte 3.1.6

_Measured 2026-12-02T05:50:38+00:00_

The full published report, including the headline page: <https://sailantis.github.io/azera-competition/benchmarks/view-engine.html>
<!-- view-engine:end -->
