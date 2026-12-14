---
title: "Markdown Feature Tour"
description: "A short tour of what PurplePlatypus Markdown looks like in WordPress."
tags: [markdown, purpleplatypus]
---
# Markdown Feature Tour

Write in **PurplePlatypus**, import into WordPress, and keep editing in Markdown. Text can have subscripts like H~2~O, superscripts like E = mc^2^, ++underlines++, ~~strikethrough~~ and emoji :rocket: :tada:.

> [!TIP]
> The Markdown is stored as written. Edit it in WordPress, or re-import a new version of the file at any time.

## Math

The quadratic formula is $x = \frac{-b \pm \sqrt{b^2 - 4ac}}{2a}$, and a classic integral:

$$
\int_{0}^{\infty} e^{-x^2}\,dx = \frac{\sqrt{\pi}}{2}
$$

## Diagrams

```mermaid
flowchart LR
    A[Write] --> B[Import]
    B --> C{Looks right?}
    C -- Yes --> D[Publish]
    C -- No --> E[Edit]
    E --> C
```

## Code

```python
def fibonacci(n):
    """Return the first n Fibonacci numbers."""
    a, b = 0, 1
    for _ in range(n):
        yield a
        a, b = b, a + b

print(list(fibonacci(10)))
```

## Tables and task lists

| Feature          | Markdown          | Result      |
| :--------------- | :---------------- | :---------: |
| Math             | `$...$`           | MathJax     |
| Diagrams         | `` ```mermaid ``  | Mermaid     |
| Code             | `` ```python ``   | highlight.js|

- [x] Import the Markdown and its images
- [x] Preview before saving
- [ ] Publish

## Images

![The PurplePlatypus mascot](mascot_cartoon.svg){width=45%}
