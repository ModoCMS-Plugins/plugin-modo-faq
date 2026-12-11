# Changelog

## 1.0.0 – 2026-12-11

- First public release.
- FAQ sets and questions stored in SQLite (`modo_faq_sets`, `modo_faq_items`).
- Admin CRUD for sets and questions, ordering, draft/published status.
- Shortcodes `[modo_faq id="slug"]`, `[modo_faq category="..."]` and `limit`.
- Template helper `modo_faq(string $slug, array $args = [])`.
- Accessible `<details>/<summary>` output with no JavaScript requirement.
- Optional JS accordion enhancement and ARIA state sync.
- Allowlisted answer HTML with script and event-attribute stripping.
- JSON-LD FAQPage output only when questions and answers exist.
- JSON import/export with replace-or-append mode.
- Settings for default open state, JSON-LD and visual style.
- Polish and English interface.
