# Reader fixtures

`sample.epub` is a hand-built, original-content EPUB (two chapters, one PNG).

`sample.mobi` and `sample.fb2` were generated from it with Calibre 7.6
(`ebook-convert sample.epub sample.mobi`, `ebook-convert sample.epub sample.fb2`).
They contain only this repository's own fixture text, no third-party book
content, and exist to exercise the real-world output of an established
converter rather than a hand-rolled writer that could mirror our parser's
assumptions.

Regenerate with any Calibre release if the fixtures ever need updating; the
assertions only rely on the two chapter sentences.
