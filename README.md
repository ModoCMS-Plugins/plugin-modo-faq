# Modo FAQ

[English version](README.en.md)

Zestawy pytań i odpowiedzi dla **Modo CMS 3.x**. Wtyczka renderuje dostępne
`<details>/<summary>`, nie wymaga JavaScriptu i może publikować dane
strukturalne `FAQPage`. Odpowiedzi są sanityzowane do bezpiecznego podzbioru
HTML.

Repozytorium: [ModoCMS-Plugins/plugin-modo-faq](https://github.com/ModoCMS-Plugins/plugin-modo-faq)

☕ Wsparcie: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Instalacja

1. Pobierz repozytorium (**Code → Download ZIP**) albo sklonuj je.
2. Skopiuj **zawartość** archiwum do katalogu `plugins/modo-faq/` w instalacji Modo CMS:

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

3. W panelu otwórz **Wtyczki → Wtyczki** i włącz **Modo FAQ**.
4. Otwórz **Wtyczki → Modo FAQ** (lub pozycję **FAQ** w menu), aby utworzyć pierwszy zestaw.
5. Wyczyść cache stron (Panel → Cache), jeśli jest włączony.

Wymagania: PHP 8.0+, Modo CMS 3.0+. Bez Composera i bez CDN.

---

## 2. Funkcje

- zestawy pytań i odpowiedzi z własnym slugiem, tytułem i opisem,
- pytania z kolejnością ręczną oraz statusem `Opublikowane` / `Szkic`,
- dostępne renderowanie `<details>/<summary>` — działa bez JavaScriptu,
- opcjonalny skrypt ujednolicający stan `aria-expanded` i tryb akordeonu,
- shortcode `[modo_faq id="slug"]`, `[modo_faq category="..."]` i `limit`,
- funkcja szablonu `modo_faq(string $slug, array $args = []): string`,
- JSON-LD `FAQPage` tylko wtedy, gdy zestaw ma pytania z odpowiedziami,
- bezpieczna allowlista HTML odpowiedzi (`p`, `br`, `ul`, `ol`, `li`, `strong`, `em`, `a`, `code`, `pre`, `blockquote`, `h3`, `h4`),
- usuwanie skryptów, ramek, atrybutów `on*` i niebezpiecznych protokołów,
- import i eksport JSON z trybem zastąpienia lub dopisania pytań,
- ustawienia: domyślnie otwarte odpowiedzi, JSON-LD, styl wyświetlania,
- polski i angielski interfejs,
- zero zewnętrznych zależności.

---

## 3. Shortcode

```text
[modo_faq id="dostawa"]
```

| Atrybut | Znaczenie |
| --- | --- |
| `id` | Slug zestawu (lub jego ID liczbowe). |
| `category` | Dopasowuje slug albo tytuł zestawu. Zestawy pełnią rolę kategorii. Wartość `all` lub `*` wyświetla wszystkie zestawy. |
| `limit` | Maksymalna liczba pytań (0–500). |
| `open` | `1`/`0` — wymusza stan początkowy odpowiedzi. |
| `schema` | `1`/`0` — włącza lub wyłącza JSON-LD dla tego bloku. |
| `style` | `default`, `boxed` lub `minimal`. |
| `show_title` | `0` ukrywa tytuł zestawu. |
| `accordion` | `1` włącza opcjonalne zamykanie pozostałych odpowiedzi przez JS. |

Przykłady:

```text
[modo_faq id="dostawa" limit="5"]
[modo_faq category="płatności" style="boxed"]
[modo_faq limit="10"]
```

`limit` bez `id`/`category` wyświetla pytania ze wszystkich zestawów.

---

## 4. Funkcja szablonu

```php
<?php echo modo_faq('dostawa', ['limit' => 5, 'style' => 'boxed']); ?>
```

Pusta wartość sluga renderuje wszystkie zestawy:

```php
<?php echo modo_faq('', ['limit' => 10]); ?>
```

Funkcja zwraca gotowy, bezpieczny HTML. Nie należy go ponownie escapować.

---

## 5. Panel administracyjny

- **Zestawy** — lista, tworzenie, edycja i usuwanie zestawów, licznik pytań, gotowy shortcode.
- **Edycja zestawu** — tytuł, slug, opis oraz pytania z kolejnością i statusem.
- **Import / eksport** — pełny eksport JSON, eksport pojedynczego zestawu, import z pliku lub wklejonego JSON.
- **Ustawienia** — domyślnie otwarte odpowiedzi, JSON-LD i styl.

Wymagane uprawnienie: `manage_pages` albo `manage_settings`. Wszystkie operacje
zapisujące korzystają z tokenu CSRF. Po zapisie panel wraca do właściwego widoku
(PRG) z komunikatem.

Import obsługuje maksymalnie 200 zestawów i 1000 pytań na zestaw; plik JSON może
mieć do 2 MB. Przy włączonym zastępowaniu pytania istniejącego zestawu o tym
samym slugu są usuwane przed importem.

---

## 6. Bezpieczeństwo i dane

- Odpowiedzi są czyszczone przez allowlistę tagów i atrybutów. Skrypty, style,
  ramki, formularze i atrybuty `on*` są usuwane.
- Linki dozwolone są tylko dla `http`, `https`, `mailto`, `tel` oraz adresów
  względnych; linki zewnętrzne otrzymują `rel="noopener noreferrer nofollow"`.
- Wszystkie dane wyjściowe poza dozwolonym HTML odpowiedzi są escapowane.
- Tabele: `modo_faq_sets` i `modo_faq_items`. Wersja schematu jest zapisana
  w kluczu `mfq_schema_version` tabeli `settings`.
- Ustawienia trafiają do tabeli `settings` z prefiksem `mfq_`.
- Dezaktywacja wtyczki niczego nie usuwa. Aby usunąć dane, usuń tabele
  `modo_faq_*` oraz klucze `mfq_*` z tabeli `settings`.

---

## 7. Ograniczenia

- Zestawy są jednocześnie kategoriami — schemat nie zawiera osobnej tabeli kategorii.
- Brak paginacji odpowiedzi; długie zestawy warto dzielić na kilka setów.
- Edytor odpowiedzi jest polem tekstowym na dozwolony HTML, a nie edytorem WYSIWYG.
- JSON-LD jest dodawany raz na zestaw w danym żądaniu, aby uniknąć duplikatów.
- Wtyczka nie wymaga JavaScriptu; skrypt `faq.js` jest wyłącznie ulepszeniem.

---

## Inspiracja

- **FAQ** — **Martin Vlcek**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-FAQ). Inspiracja funkcjonalna; implementacja dla Modo CMS została napisana od zera i nie kopiuje kodu oryginału.

## 8. Licencja

MIT — szczegóły w pliku [LICENSE](LICENSE).
