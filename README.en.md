# Modo FAQ

[Wersja polska](README.md)

FAQ sets for **Modo CMS 3.x**. The plugin renders accessible
`<details>/<summary>` blocks, needs no JavaScript and can emit `FAQPage`
structured data. Answers are sanitised against a safe HTML subset.

Repository: [ModoCMS-Plugins/plugin-modo-faq](https://github.com/ModoCMS-Plugins/plugin-modo-faq)

☕ Support: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Installation

1. Download the repository (**Code → Download ZIP**) or clone it.
2. Copy the **contents** of the archive into `plugins/modo-faq/` in your Modo CMS installation:

   ```text
   plugins/
   └── modo-faq/
       ├── modo-faq.php
       ├── plugin.json
       ├── assets/
       │   ├── faq.css
       │   ├── faq.js
       │   ├── admin.css
       │   └── lang/
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. In the admin, open **Plugins → Plugins** and enable **Modo FAQ**.
4. Open **Plugins → Modo FAQ** (or the **FAQ** sidebar item) to create your first set.
5. Purge the page cache (Dashboard → Cache) if caching is enabled.

Requirements: PHP 8.0+, Modo CMS 3.0+. No Composer, no CDN.

---

## 2. Features

- FAQ sets with slug, title and description,
- questions with manual ordering and `Published` / `Draft` status,
- accessible `<details>/<summary>` output that works without JavaScript,
- optional JS enhancement for `aria-expanded` and single-open accordion mode,
- shortcodes `[modo_faq id="slug"]`, `[modo_faq category="..."]` and `limit`,
- template helper `modo_faq(string $slug, array $args = []): string`,
- JSON-LD `FAQPage` only when a set contains questions with answers,
- allowlisted answer HTML (`p`, `br`, `ul`, `ol`, `li`, `strong`, `em`, `a`, `code`, `pre`, `blockquote`, `h3`, `h4`),
- removal of scripts, frames, `on*` attributes and unsafe protocols,
- JSON import/export with replace-or-append mode,
- settings for default-open answers, JSON-LD and display style,
- Polish and English interface,
- no external dependencies.

---

## 3. Shortcode

```text
[modo_faq id="shipping"]
```

| Attribute | Meaning |
| --- | --- |
| `id` | Set slug (or numeric ID). |
| `category` | Matches a set slug or title. Sets act as categories. `all` or `*` renders every set. |
| `limit` | Maximum number of questions (0–500). |
| `open` | `1`/`0` — forces the initial answer state. |
| `schema` | `1`/`0` — enables or disables JSON-LD for this block. |
| `style` | `default`, `boxed` or `minimal`. |
| `show_title` | `0` hides the set title. |
| `accordion` | `1` enables optional JS closing of other answers. |

Examples:

```text
[modo_faq id="shipping" limit="5"]
[modo_faq category="payments" style="boxed"]
[modo_faq limit="10"]
```

`limit` without `id`/`category` renders questions from every set.

---

## 4. Template function

```php
<?php echo modo_faq('shipping', ['limit' => 5, 'style' => 'boxed']); ?>
```

An empty slug renders all sets:

```php
<?php echo modo_faq('', ['limit' => 10]); ?>
```

The function returns safe HTML. Do not escape it again.

---

## 5. Admin panel

- **Sets** — list, create, edit and delete sets, question counts, ready-to-copy shortcode.
- **Set editor** — title, slug, description and questions with order and status.
- **Import / export** — full JSON export, per-set export, import from a file or pasted JSON.
- **Settings** — default-open answers, JSON-LD and style.

Required capability: `manage_pages` or `manage_settings`. Every write operation
is CSRF-protected. After a save the panel redirects back to the correct view
(PRG) with a notice.

Import accepts up to 200 sets and 1000 questions per set; the JSON file may be
up to 2 MB. With “replace” enabled, questions in an existing set with the same
slug are deleted before import.

---

## 6. Security and data

- Answers are cleaned with a tag/attribute allowlist. Scripts, styles, frames,
  forms and `on*` attributes are stripped.
- Links are limited to `http`, `https`, `mailto`, `tel` and relative URLs;
  external links receive `rel="noopener noreferrer nofollow"`.
- All output outside the allowlisted answer HTML is escaped.
- Tables: `modo_faq_sets` and `modo_faq_items`. The schema version is stored in
  the `mfq_schema_version` key of the `settings` table.
- Settings live in the `settings` table with the `mfq_` prefix.
- Deactivating the plugin removes nothing. To delete all data, drop the
  `modo_faq_*` tables and remove the `mfq_*` keys from `settings`.

---

## 7. Limitations

- Sets double as categories — the schema has no separate category table.
- There is no answer pagination; split very long FAQs into multiple sets.
- The answer editor is a plain textarea for the allowed HTML, not a WYSIWYG editor.
- JSON-LD is emitted once per set per request to avoid duplicates.
- JavaScript is never required; `faq.js` is a progressive enhancement only.

---

## Credits

- **FAQ** — **Martin Vlcek**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-FAQ). Functional inspiration only; the Modo CMS implementation was written independently and does not copy the original code.

## 8. License

MIT — see [LICENSE](LICENSE).
