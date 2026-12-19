# BookCheck

Read and organize your books in Nextcloud Files — library, reader, progress, and optional LearnCheck reading proof.

BookCheck turns the books already stored in your Nextcloud Files into a personal library you can actually read in: EPUB, PDF, comics and more open in the browser, your place is kept, and highlights and notes stay private per user. Files remain the only master — BookCheck indexes and reads what you already have access to.

Supported readers: EPUB/KEPUB/MOBI/AZW3/AZW/FB2, PDF, DjVu, CBZ/CBR/CB7. Progress, highlights, notes, bookmarks and reading stats are stored per user. LearnCheck integration for assigned reading and completion proof is optional.

Web app is free (AGPL-3.0-or-later). Optional companion/agent/AI features require a BookCheck license.

## Installation

This is a Nextcloud app. Copy the `bookcheck` folder into your Nextcloud `apps/` directory (or install the release tarball from the App Store) and enable it with:

```bash
php occ app:enable bookcheck
```

## Development

```bash
composer install
composer test      # unit + integration suites (phpunit.xml)
```

## License

AGPL-3.0-or-later — see `LICENSE`.
