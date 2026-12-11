<?php
/**
 * Plugin Name: Modo FAQ
 * Description: Zestawy pytań i odpowiedzi z dostępnym renderowaniem <details>/<summary>, shortcode'ami, JSON-LD FAQPage oraz importem i eksportem JSON.
 * Version: 1.0.0
 * Author: multicolor-rgb
 * Author URI: https://ko-fi.com/multicolorplugins
 * Plugin URI: https://github.com/ModoCMS-Plugins/plugin-modo-faq
 * Text Domain: modo-faq
 * Credits: FAQ by Martin Vlcek (functional inspiration).
 *
 * @package ModoFaq
 */
declare(strict_types=1);

if (!class_exists('ModoFaq')) {
    final class ModoFaq
    {
        public const ID             = 'modo-faq';
        public const VERSION        = '1.0.0';
        public const OPT_PREFIX     = 'mfq_';
        public const SCHEMA_KEY     = 'mfq_schema_version';
        public const SCHEMA_VERSION = '1';
        public const REPO_URL       = 'https://github.com/ModoCMS-Plugins/plugin-modo-faq';
        public const DONATE_URL     = 'https://ko-fi.com/multicolorplugins';

        /** @var array<string,string> */
        private static array $defaults = [
            'default_open' => '0',        // 1 | 0
            'schema'       => '1',        // 1 | 0
            'style'        => 'default',  // default | boxed | minimal
        ];

        /** @var array<int,string> */
        private static array $allowedTags = [
            'p', 'br', 'ul', 'ol', 'li', 'strong', 'em', 'a', 'code', 'pre', 'blockquote', 'h3', 'h4',
        ];

        /** @var array<string,string>|null */
        private static ?array $dictionary = null;

        private static string $language = 'pl';

        private static bool $booted = false;

        private static bool $rendered = false;

        private static bool $cssDone = false;

        private static bool $jsDone = false;

        /** @var array<string,bool> */
        private static array $usedIds = [];

        /** @var array<int,bool> */
        private static array $schemaPrinted = [];

        /** @var array<string,string>|null */
        private static ?array $settingsCache = null;

        public static function init(): void
        {
            if (self::$booted) {
                return;
            }
            self::$booted = true;

            self::loadLanguage();
            self::ensureSchema();

            if (function_exists('register_plugin')) {
                register_plugin(
                    self::ID,
                    'Modo FAQ',
                    self::VERSION,
                    'multicolor-rgb',
                    self::DONATE_URL,
                    self::t('plugin_desc'),
                    'settings',
                    'ModoFaq::renderAdmin'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true
                && function_exists('createSideMenu')
                && class_exists('\Core\Auth')
                && \Core\Auth::can('manage_settings')) {
                createSideMenu(
                    self::ID,
                    self::t('menu'),
                    self::ID,
                    '<svg class="nav-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                self::handleAdminRequest();
                if (class_exists('\Core\Hooks')) {
                    \Core\Hooks::addAction('admin_head', [self::class, 'adminAssets']);
                }
            } else {
                if (class_exists('\Core\Hooks')) {
                    \Core\Hooks::addFilter('the_content', [self::class, 'filterContent'], 20);
                    \Core\Hooks::addAction('theme_head', [self::class, 'headAssets']);
                    \Core\Hooks::addAction('theme_footer', [self::class, 'footerAssets']);
                }
            }
        }

        // ---------------------------------------------------------------------
        // Baza danych i ustawienia
        // ---------------------------------------------------------------------

        private static function db(): ?\PDO
        {
            try {
                if (!class_exists('\Core\Database')) {
                    return null;
                }
                return \Core\Database::getConnection();
            } catch (\Throwable $e) {
                return null;
            }
        }

        private static function ensureSchema(): void
        {
            $db = self::db();
            if ($db === null) {
                return;
            }

            try {
                $db->exec("CREATE TABLE IF NOT EXISTS modo_faq_sets (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    slug TEXT UNIQUE NOT NULL,
                    title TEXT NOT NULL,
                    description TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mfq_sets_slug ON modo_faq_sets(slug)");

                $db->exec("CREATE TABLE IF NOT EXISTS modo_faq_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    set_id INTEGER NOT NULL REFERENCES modo_faq_sets(id) ON DELETE CASCADE,
                    question TEXT NOT NULL,
                    answer TEXT,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    status TEXT NOT NULL DEFAULT 'published'
                )");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mfq_items_set ON modo_faq_items(set_id)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mfq_items_order ON modo_faq_items(set_id, sort_order, id)");

                $db->prepare("INSERT INTO settings (key, value) VALUES (:k, :v)
                    ON CONFLICT(key) DO NOTHING")
                    ->execute([':k' => self::SCHEMA_KEY, ':v' => self::SCHEMA_VERSION]);
            } catch (\Throwable $e) {
                // The plugin must never take the site down because of an optional table.
            }
        }

        /** @return array<string,string> */
        public static function settings(): array
        {
            if (self::$settingsCache !== null) {
                return self::$settingsCache;
            }

            $settings = self::$defaults;
            try {
                if (!class_exists('\Core\Database')) {
                    self::$settingsCache = $settings;
                    return $settings;
                }
                $db = \Core\Database::getConnection();
                $rows = $db->query("SELECT key, value FROM settings WHERE key GLOB 'mfq_*'")->fetchAll() ?: [];
                foreach ($rows as $row) {
                    $key = (string) ($row['key'] ?? '');
                    if (str_starts_with($key, self::OPT_PREFIX)) {
                        $name = substr($key, strlen(self::OPT_PREFIX));
                        if ($name !== '') {
                            $settings[$name] = (string) ($row['value'] ?? '');
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to defaults; settings must never break a page.
            }

            self::$settingsCache = $settings;
            return $settings;
        }

        public static function clearSettingsCache(): void
        {
            self::$settingsCache = null;
        }

        public static function opt(string $key, ?string $default = null): string
        {
            $settings = self::settings();
            if (array_key_exists($key, $settings)) {
                return (string) $settings[$key];
            }
            return (string) ($default ?? self::$defaults[$key] ?? '');
        }

        public static function bool(string $key, ?bool $default = null): bool
        {
            $fallback = $default !== null ? ($default ? '1' : '0') : (self::$defaults[$key] ?? '0');
            return self::opt($key, $fallback) === '1';
        }

        private static function setOpt(string $key, string $value): void
        {
            $db = self::db();
            if ($db === null) {
                return;
            }
            try {
                $db->prepare("INSERT INTO settings (key, value) VALUES (:k, :v)
                    ON CONFLICT(key) DO UPDATE SET value = :v2")
                    ->execute([':k' => self::OPT_PREFIX . $key, ':v' => $value, ':v2' => $value]);
                if (self::$settingsCache !== null) {
                    self::$settingsCache[$key] = $value;
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        // ---------------------------------------------------------------------
        // Administracja: obsługa żądań (przed wyjściem HTML)
        // ---------------------------------------------------------------------

        private static function canManage(): bool
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::check()) {
                return false;
            }
            return \Core\Auth::can('manage_pages') || \Core\Auth::can('manage_settings');
        }

        private static function handleAdminRequest(): void
        {
            $isPluginPage = (($_GET['id'] ?? '') === self::ID);
            if (!$isPluginPage && !isset($_POST['mfq_action'])) {
                return;
            }
            if (!self::canManage()) {
                return;
            }

            if (isset($_GET['mfq_export'])) {
                self::handleExport(self::queryString('mfq_export'));
            }

            if (isset($_GET['mfq_delete'])) {
                if (!\Core\Security::verifyCsrfToken(self::queryString('csrf'))) {
                    self::redirect(self::adminUrl(['mfq_view' => 'list', 'mfq_err' => 'csrf']));
                }
                self::deleteSet(self::queryInt('mfq_delete'));
                return;
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                return;
            }

            $actionRaw = $_POST['mfq_action'] ?? '';
            $action = is_scalar($actionRaw) ? (string) $actionRaw : '';
            if ($action === '') {
                return;
            }

            $csrfRaw = $_POST['mfq_csrf'] ?? '';
            if (!\Core\Security::verifyCsrfToken(is_scalar($csrfRaw) ? (string) $csrfRaw : '')) {
                self::redirect(self::adminUrl(['mfq_view' => 'list', 'mfq_err' => 'csrf']));
            }

            switch ($action) {
                case 'save_set':
                    self::saveSetFromPost();
                    break;
                case 'save_settings':
                    self::saveSettingsFromPost();
                    break;
                case 'import':
                    self::importFromPost();
                    break;
            }
        }

        private static function saveSetFromPost(): void
        {
            $setIdRaw = $_POST['set_id'] ?? 0;
            $setId = is_scalar($setIdRaw) ? (int) $setIdRaw : 0;
            $db = self::db();
            if ($db === null) {
                self::redirectError(['mfq_view' => 'set', 'sid' => $setId], 'db');
            }

            $titleRaw = $_POST['set_title'] ?? '';
            $title = self::plainText(is_scalar($titleRaw) ? (string) $titleRaw : '', 200);
            if ($title === '') {
                self::redirectError(['mfq_view' => 'set', 'sid' => $setId], 'title');
            }

            $descRaw     = $_POST['set_description'] ?? '';
            $slugRaw     = $_POST['set_slug'] ?? $title;
            $description = self::plainText(is_scalar($descRaw) ? (string) $descRaw : '', 1000);
            $slug        = self::uniqueSetSlug(is_scalar($slugRaw) ? (string) $slugRaw : $title, $setId);

            try {
                $db->beginTransaction();

                if ($setId > 0) {
                    $stmt = $db->prepare('UPDATE modo_faq_sets SET slug = :s, title = :t, description = :d WHERE id = :id');
                    $stmt->execute([':s' => $slug, ':t' => $title, ':d' => $description, ':id' => $setId]);
                } else {
                    $stmt = $db->prepare('INSERT INTO modo_faq_sets (slug, title, description) VALUES (:s, :t, :d)');
                    $stmt->execute([':s' => $slug, ':t' => $title, ':d' => $description]);
                    $setId = (int) $db->lastInsertId();
                }

                self::saveItemsFromPost($db, $setId);
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                self::redirectError(['mfq_view' => 'set', 'sid' => $setId], 'db');
            }

            if (class_exists('\Core\PageCache')) {
                \Core\PageCache::purge();
            }
            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_faq.set.save', 'faq:' . $setId, ['slug' => $slug]);
            }

            self::redirect(self::adminUrl(['mfq_view' => 'set', 'sid' => $setId, 'mfq_msg' => 'saved']));
        }

        private static function saveItemsFromPost(\PDO $db, int $setId): void
        {
            $questions = $_POST['item_question'] ?? [];
            if (!is_array($questions)) {
                return;
            }

            $update = $db->prepare('UPDATE modo_faq_items
                SET question = :q, answer = :a, sort_order = :o, status = :st
                WHERE id = :id AND set_id = :sid');
            $insert = $db->prepare('INSERT INTO modo_faq_items (set_id, question, answer, sort_order, status)
                VALUES (:sid, :q, :a, :o, :st)');
            $delete = $db->prepare('DELETE FROM modo_faq_items WHERE id = :id AND set_id = :sid');

            foreach (array_keys($questions) as $index) {
                $idRaw     = $_POST['item_id'][$index] ?? 0;
                $itemId    = is_scalar($idRaw) ? (int) $idRaw : 0;
                $isDeleted = !empty($_POST['item_delete'][$index]);

                if ($isDeleted) {
                    if ($itemId > 0) {
                        $delete->execute([':id' => $itemId, ':sid' => $setId]);
                    }
                    continue;
                }

                $questionRaw = $_POST['item_question'][$index] ?? '';
                if (!is_scalar($questionRaw)) {
                    continue;
                }
                $question = self::plainText((string) $questionRaw, 500);
                if ($question === '') {
                    if ($itemId > 0) {
                        $delete->execute([':id' => $itemId, ':sid' => $setId]);
                    }
                    continue;
                }

                $answerRaw = $_POST['item_answer'][$index] ?? '';
                $sortRaw   = $_POST['item_sort'][$index] ?? 0;
                $statusRaw = $_POST['item_status'][$index] ?? 'published';

                $answer = self::sanitizeAnswer(is_scalar($answerRaw) ? (string) $answerRaw : '');
                $sort   = is_scalar($sortRaw) ? max(0, min(99999, (int) $sortRaw)) : 0;
                $status = is_scalar($statusRaw) ? (string) $statusRaw : 'published';
                $status = in_array($status, ['published', 'draft'], true) ? $status : 'published';

                if ($itemId > 0) {
                    $update->execute([
                        ':q' => $question, ':a' => $answer, ':o' => $sort, ':st' => $status,
                        ':id' => $itemId, ':sid' => $setId,
                    ]);
                } else {
                    $insert->execute([
                        ':sid' => $setId, ':q' => $question, ':a' => $answer, ':o' => $sort, ':st' => $status,
                    ]);
                }
            }
        }

        private static function deleteSet(int $id): void
        {
            if ($id <= 0) {
                return;
            }
            $db = self::db();
            if ($db === null) {
                return;
            }

            try {
                $db->beginTransaction();
                $db->prepare('DELETE FROM modo_faq_items WHERE set_id = :id')->execute([':id' => $id]);
                $db->prepare('DELETE FROM modo_faq_sets WHERE id = :id')->execute([':id' => $id]);
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                self::redirectError(['mfq_view' => 'list'], 'db');
            }

            if (class_exists('\Core\PageCache')) {
                \Core\PageCache::purge();
            }
            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_faq.set.delete', 'faq:' . $id);
            }

            self::redirect(self::adminUrl(['mfq_view' => 'list', 'mfq_msg' => 'deleted']));
        }

        private static function saveSettingsFromPost(): void
        {
            $styleRaw = $_POST['style'] ?? 'default';
            $style = is_scalar($styleRaw) ? (string) $styleRaw : 'default';
            if (!in_array($style, ['default', 'boxed', 'minimal'], true)) {
                $style = 'default';
            }

            self::setOpt('default_open', !empty($_POST['default_open']) ? '1' : '0');
            self::setOpt('schema', !empty($_POST['schema']) ? '1' : '0');
            self::setOpt('style', $style);

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_faq.settings', self::ID);
            }
            if (class_exists('\Core\PageCache')) {
                \Core\PageCache::purge();
            }

            self::redirect(self::adminUrl(['mfq_view' => 'settings', 'mfq_msg' => 'settings']));
        }

        private static function importFromPost(): void
        {
            $raw = '';
            $file = $_FILES['mfq_import_file'] ?? null;
            if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                if ((int) ($file['size'] ?? 0) > 2 * 1024 * 1024) {
                    self::redirectError(['mfq_view' => 'import'], 'too_large');
                }
                $raw = (string) file_get_contents((string) ($file['tmp_name'] ?? ''));
            } else {
                $jsonRaw = $_POST['mfq_import_json'] ?? '';
                $raw = trim(is_scalar($jsonRaw) ? (string) $jsonRaw : '');
            }

            if ($raw === '') {
                self::redirectError(['mfq_view' => 'import'], 'empty');
            }
            if (strlen($raw) > 2 * 1024 * 1024) {
                self::redirectError(['mfq_view' => 'import'], 'too_large');
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                self::redirectError(['mfq_view' => 'import'], 'invalid');
            }

            $sets = $decoded['sets'] ?? $decoded;
            if (!is_array($sets) || $sets === []) {
                self::redirectError(['mfq_view' => 'import'], 'invalid');
            }
            if (count($sets) > 200) {
                self::redirectError(['mfq_view' => 'import'], 'too_many');
            }

            $replace = !empty($_POST['mfq_import_replace']);
            $db      = self::db();
            if ($db === null) {
                self::redirectError(['mfq_view' => 'import'], 'db');
            }

            $importedSets  = 0;
            $importedItems = 0;

            try {
                $db->beginTransaction();

                $findSet = $db->prepare('SELECT id, slug FROM modo_faq_sets WHERE slug = :s LIMIT 1');
                $updSet  = $db->prepare('UPDATE modo_faq_sets SET title = :t, description = :d WHERE id = :id');
                $insSet  = $db->prepare('INSERT INTO modo_faq_sets (slug, title, description) VALUES (:s, :t, :d)');
                $delItems = $db->prepare('DELETE FROM modo_faq_items WHERE set_id = :id');
                $insItem = $db->prepare('INSERT INTO modo_faq_items (set_id, question, answer, sort_order, status)
                    VALUES (:sid, :q, :a, :o, :st)');

                foreach ($sets as $set) {
                    if (!is_array($set)) {
                        continue;
                    }

                    $titleRaw = $set['title'] ?? '';
                    $slugRaw  = $set['slug'] ?? '';
                    $descRaw  = $set['description'] ?? '';
                    $title = self::plainText(is_scalar($titleRaw) ? (string) $titleRaw : '', 200);
                    $slug  = self::slugify(is_scalar($slugRaw) ? (string) $slugRaw : $title);
                    if ($slug === '') {
                        $slug = 'faq-' . ($importedSets + 1);
                    }
                    if ($title === '') {
                        $title = $slug;
                    }
                    $description = self::plainText(is_scalar($descRaw) ? (string) $descRaw : '', 1000);

                    $findSet->execute([':s' => $slug]);
                    $existing = $findSet->fetch(\PDO::FETCH_ASSOC);

                    if ($existing) {
                        $setId = (int) $existing['id'];
                        $updSet->execute([':t' => $title, ':d' => $description, ':id' => $setId]);
                        if ($replace) {
                            $delItems->execute([':id' => $setId]);
                        }
                    } else {
                        $slug = self::uniqueSetSlug($slug, 0);
                        $insSet->execute([':s' => $slug, ':t' => $title, ':d' => $description]);
                        $setId = (int) $db->lastInsertId();
                    }

                    $items = $set['items'] ?? [];
                    if (!is_array($items)) {
                        $items = [];
                    }
                    $items = array_slice($items, 0, 1000);
                    foreach ($items as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $questionRaw = $item['question'] ?? '';
                        $answerRaw   = $item['answer'] ?? '';
                        $sortRaw     = $item['sort_order'] ?? 0;
                        $statusRaw   = $item['status'] ?? 'published';

                        $question = self::plainText(is_scalar($questionRaw) ? (string) $questionRaw : '', 500);
                        if ($question === '') {
                            continue;
                        }
                        $answer = self::sanitizeAnswer(is_scalar($answerRaw) ? (string) $answerRaw : '');
                        $sort   = is_scalar($sortRaw) ? max(0, min(99999, (int) $sortRaw)) : 0;
                        $status = is_scalar($statusRaw) ? (string) $statusRaw : 'published';
                        $status = in_array($status, ['published', 'draft'], true) ? $status : 'published';

                        $insItem->execute([
                            ':sid' => $setId, ':q' => $question, ':a' => $answer,
                            ':o' => $sort, ':st' => $status,
                        ]);
                        $importedItems++;
                    }

                    $importedSets++;
                }

                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                self::redirectError(['mfq_view' => 'import'], 'invalid');
            }

            if (class_exists('\Core\PageCache')) {
                \Core\PageCache::purge();
            }
            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_faq.import', self::ID, ['sets' => $importedSets, 'items' => $importedItems]);
            }

            self::redirect(self::adminUrl(['mfq_view' => 'list', 'mfq_msg' => 'imported']));
        }

        private static function handleExport(string $what): void
        {
            if (!\Core\Security::verifyCsrfToken(self::queryString('csrf'))) {
                http_response_code(403);
                echo 'Invalid CSRF token';
                exit;
            }

            $db = self::db();
            if ($db === null) {
                http_response_code(500);
                echo 'Database unavailable';
                exit;
            }

            $sets = [];
            if ($what === 'all' || $what === '') {
                $rows = $db->query('SELECT * FROM modo_faq_sets ORDER BY title, id')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } else {
                $stmt = $db->prepare('SELECT * FROM modo_faq_sets WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => (int) $what]);
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            }

            foreach ($rows as $row) {
                $setId = (int) $row['id'];
                $items = self::itemsForSet($setId, false);
                $exportItems = [];
                foreach ($items as $item) {
                    $exportItems[] = [
                        'question'   => (string) $item['question'],
                        'answer'     => (string) $item['answer'],
                        'sort_order' => (int) $item['sort_order'],
                        'status'     => (string) $item['status'],
                    ];
                }
                $sets[] = [
                    'slug'        => (string) $row['slug'],
                    'title'       => (string) $row['title'],
                    'description' => (string) ($row['description'] ?? ''),
                    'created_at'  => (string) ($row['created_at'] ?? ''),
                    'items'       => $exportItems,
                ];
            }

            $payload = [
                'plugin'      => self::ID,
                'version'     => self::VERSION,
                'exported_at' => gmdate('c'),
                'sets'        => $sets,
            ];

            $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                http_response_code(500);
                echo 'Export failed';
                exit;
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('modo_faq.export', self::ID, ['sets' => count($sets)]);
            }

            $filename = self::ID . '-export-' . gmdate('Ymd-His') . '.json';
            header('Content-Type: application/json; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo $json;
            exit;
        }

        // ---------------------------------------------------------------------
        // Administracja: widoki
        // ---------------------------------------------------------------------

        public static function renderAdmin(): void
        {
            if (!self::canManage()) {
                echo '<div class="card"><p>' . self::esc(self::t('no_access')) . '</p></div>';
                return;
            }

            $view = self::queryString('mfq_view', 'list');
            if (!in_array($view, ['list', 'set', 'settings', 'import'], true)) {
                $view = 'list';
            }

            $notice = null;
            $msg = self::queryString('mfq_msg');
            $err = self::queryString('mfq_err');
            $map = [
                'saved'    => 'set_saved',
                'deleted'  => 'set_deleted',
                'settings' => 'settings_saved',
                'imported' => 'import_ok',
            ];
            $errors = [
                'csrf'      => 'csrf_error',
                'title'     => 'title_required',
                'db'        => 'db_error',
                'empty'     => 'import_empty',
                'invalid'   => 'import_invalid',
                'too_large' => 'import_too_large',
                'too_many'  => 'import_too_many',
            ];
            if (isset($map[$msg])) {
                $notice = ['type' => 'success', 'text' => self::t($map[$msg])];
            } elseif (isset($errors[$err])) {
                $notice = ['type' => 'error', 'text' => self::t($errors[$err])];
            }

            echo '<div class="mfq-admin">';

            echo '<div class="mfq-topbar">';
            echo '<div><h1 class="mfq-title">' . self::esc(self::t('plugin_name')) . '</h1>';
            echo '<p class="mfq-subtitle">' . self::esc(self::t('plugin_desc')) . '</p></div>';
            echo '<div class="mfq-topbar-actions">';
            if ($view !== 'list') {
                echo '<a class="btn btn-secondary" href="' . self::esc(self::adminUrl()) . '">&larr; ' . self::esc(self::t('back_to_sets')) . '</a>';
            }
            echo '<a class="btn btn-primary" href="' . self::esc(self::adminUrl(['mfq_view' => 'set', 'sid' => 0])) . '">+ ' . self::esc(self::t('new_set')) . '</a>';
            echo '</div></div>';

            echo '<nav class="mfq-tabs" aria-label="' . self::esc(self::t('plugin_name')) . '">';
            foreach ([
                'list'     => self::t('sets'),
                'import'   => self::t('import_export'),
                'settings' => self::t('settings'),
            ] as $tab => $label) {
                $active = ($view === $tab) ? ' is-active' : '';
                echo '<a class="mfq-tab' . $active . '" href="' . self::esc(self::adminUrl(['mfq_view' => $tab])) . '">' . self::esc($label) . '</a>';
            }
            echo '</nav>';

            if ($notice !== null) {
                $class = $notice['type'] === 'success' ? 'mfq-notice--success' : 'mfq-notice--error';
                echo '<div class="mfq-notice ' . $class . '" role="status">' . self::esc($notice['text']) . '</div>';
            }

            switch ($view) {
                case 'set':
                    self::renderSetEditor();
                    break;
                case 'settings':
                    self::renderSettings();
                    break;
                case 'import':
                    self::renderImport();
                    break;
                default:
                    self::renderList();
                    break;
            }

            echo '</div>';
        }

        private static function renderList(): void
        {
            $db = self::db();
            if ($db === null) {
                echo '<div class="card mfq-empty">' . self::esc(self::t('db_error')) . '</div>';
                return;
            }

            $sets = [];
            try {
                $sets = $db->query('SELECT * FROM modo_faq_sets ORDER BY title, id')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                $sets = [];
            }

            $counts = [];
            try {
                $rows = $db->query("SELECT set_id, COUNT(*) AS total,
                    SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published
                    FROM modo_faq_items GROUP BY set_id")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $counts[(int) $row['set_id']] = [
                        'total'     => (int) $row['total'],
                        'published' => (int) $row['published'],
                    ];
                }
            } catch (\Throwable $e) {
                $counts = [];
            }

            if ($sets === []) {
                echo '<div class="card mfq-empty"><p>' . self::esc(self::t('no_sets')) . '</p>';
                echo '<a class="btn btn-primary" href="' . self::esc(self::adminUrl(['mfq_view' => 'set', 'sid' => 0])) . '">+ ' . self::esc(self::t('new_set')) . '</a></div>';
                return;
            }

            $csrf = \Core\Security::generateCsrfToken();

            echo '<div class="table-container"><table class="pro-table mfq-table">';
            echo '<thead><tr>';
            echo '<th>' . self::esc(self::t('title')) . '</th>';
            echo '<th style="width:130px;">' . self::esc(self::t('items')) . '</th>';
            echo '<th>' . self::esc(self::t('shortcode')) . '</th>';
            echo '<th style="text-align:right;width:220px;">' . self::esc(self::t('actions')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($sets as $set) {
                $id    = (int) $set['id'];
                $slug  = (string) $set['slug'];
                $count = $counts[$id] ?? ['total' => 0, 'published' => 0];
                $sc    = '[modo_faq id="' . $slug . '"]';

                echo '<tr>';
                echo '<td><strong>' . self::esc((string) $set['title']) . '</strong>';
                echo '<div class="mfq-slug">' . self::esc($slug) . '</div>';
                if (trim((string) ($set['description'] ?? '')) !== '') {
                    echo '<div class="mfq-desc">' . self::esc((string) $set['description']) . '</div>';
                }
                echo '</td>';
                echo '<td><span class="mfq-count">' . (int) $count['published'] . ' / ' . (int) $count['total'] . '</span>';
                echo '<div class="mfq-muted">' . self::esc(self::t('published_total')) . '</div></td>';
                echo '<td><div class="mfq-shortcode"><code>' . self::esc($sc) . '</code>';
                echo '<button type="button" class="btn btn-secondary mfq-copy" data-copy="' . self::esc($sc) . '" data-copied="' . self::esc(self::t('copied')) . '">' . self::esc(self::t('copy')) . '</button></div></td>';
                echo '<td style="text-align:right;white-space:nowrap;">';
                echo '<a class="btn btn-secondary" href="' . self::esc(self::adminUrl(['mfq_view' => 'set', 'sid' => $id])) . '">' . self::esc(self::t('edit')) . '</a> ';
                echo '<a class="btn btn-secondary" href="' . self::esc(self::adminUrl(['faq_export' => $id, 'csrf' => $csrf])) . '">' . self::esc(self::t('export')) . '</a> ';
                echo '<a class="btn btn-danger-ghost mfq-confirm" href="' . self::esc(self::adminUrl(['mfq_delete' => $id, 'csrf' => $csrf])) . '" data-confirm="' . self::esc(self::t('confirm_delete_set')) . '">' . self::esc(self::t('delete')) . '</a>';
                echo '</td></tr>';
            }

            echo '</tbody></table></div>';
            self::renderListScript();
        }

        private static function renderListScript(): void
        {
            ?>
            <script>
            (function () {
                document.querySelectorAll('.mfq-copy').forEach(function (button) {
                    button.addEventListener('click', function () {
                        var text = button.getAttribute('data-copy') || '';
                        var copied = button.getAttribute('data-copied') || 'OK';
                        if (navigator.clipboard) {
                            navigator.clipboard.writeText(text);
                        }
                        var original = button.textContent;
                        button.textContent = copied;
                        window.setTimeout(function () { button.textContent = original; }, 1500);
                    });
                });
                document.querySelectorAll('.mfq-confirm').forEach(function (link) {
                    link.addEventListener('click', function (event) {
                        if (!window.confirm(link.getAttribute('data-confirm') || 'Are you sure?')) {
                            event.preventDefault();
                        }
                    });
                });
            })();
            </script>
            <?php
        }

        private static function renderSetEditor(): void
        {
            $db  = self::db();
            $sid = self::queryInt('sid');

            $set   = null;
            $items = [];
            if ($db !== null && $sid > 0) {
                try {
                    $stmt = $db->prepare('SELECT * FROM modo_faq_sets WHERE id = :id LIMIT 1');
                    $stmt->execute([':id' => $sid]);
                    $set = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                } catch (\Throwable $e) {
                    $set = null;
                }
                if ($set === null) {
                    echo '<div class="card mfq-empty">' . self::esc(self::t('set_not_found')) . '</div>';
                    return;
                }
                $items = self::itemsForSet($sid, false);
            }

            $csrf   = \Core\Security::generateCsrfToken();
            $title  = $set ? (string) $set['title'] : '';
            $slug   = $set ? (string) $set['slug'] : '';
            $desc   = $set ? (string) ($set['description'] ?? '') : '';
            $next   = 0;
            foreach ($items as $item) {
                $next = max($next, (int) $item['sort_order']);
            }
            $next += 10;

            echo '<form method="post" action="' . self::esc(self::adminUrl()) . '" class="mfq-form">';
            echo '<input type="hidden" name="mfq_action" value="save_set">';
            echo '<input type="hidden" name="mfq_csrf" value="' . self::esc($csrf) . '">';
            echo '<input type="hidden" name="set_id" value="' . $sid . '">';

            echo '<div class="card mfq-card">';
            echo '<h2 class="mfq-card-title">' . self::esc($set ? self::t('edit_set') : self::t('new_set')) . '</h2>';
            echo '<div class="mfq-grid">';
            echo '<div class="form-group"><label class="form-label" for="mfq-title">' . self::esc(self::t('title')) . '</label>';
            echo '<input class="form-control" id="mfq-title" type="text" name="set_title" maxlength="200" required value="' . self::esc($title) . '"></div>';
            echo '<div class="form-group"><label class="form-label" for="mfq-slug">' . self::esc(self::t('slug')) . '</label>';
            echo '<input class="form-control" id="mfq-slug" type="text" name="set_slug" maxlength="200" value="' . self::esc($slug) . '" placeholder="' . self::esc(self::t('slug_help')) . '"></div>';
            echo '</div>';
            echo '<div class="form-group"><label class="form-label" for="mfq-desc">' . self::esc(self::t('description')) . '</label>';
            echo '<textarea class="form-control" id="mfq-desc" name="set_description" rows="2" maxlength="1000">' . self::esc($desc) . '</textarea></div>';
            echo '</div>';

            echo '<div class="card mfq-card">';
            echo '<div class="mfq-card-head"><h2 class="mfq-card-title">' . self::esc(self::t('questions')) . '</h2>';
            echo '<button type="button" class="btn btn-secondary" id="mfq-add-item">+ ' . self::esc(self::t('add_item')) . '</button></div>';
            echo '<p class="mfq-help">' . self::esc(self::t('answer_help')) . '</p>';

            echo '<div class="mfq-items" id="mfq-items">';
            if ($items === []) {
                self::renderItemRow('0', null, $next);
            } else {
                foreach ($items as $index => $item) {
                    self::renderItemRow((string) $index, $item, $next);
                }
            }
            echo '</div>';
            echo '</div>';

            echo '<div class="mfq-form-actions">';
            echo '<button type="submit" class="btn btn-primary">' . self::esc(self::t('save')) . '</button>';
            echo '<a class="btn btn-secondary" href="' . self::esc(self::adminUrl()) . '">' . self::esc(self::t('cancel')) . '</a>';
            if ($set !== null) {
                echo '<a class="btn btn-danger-ghost mfq-confirm" href="' . self::esc(self::adminUrl(['mfq_delete' => $sid, 'csrf' => $csrf])) . '" data-confirm="' . self::esc(self::t('confirm_delete_set')) . '">' . self::esc(self::t('delete_set')) . '</a>';
            }
            echo '</div>';
            echo '</form>';

            self::renderEditorScript($next, max(1, count($items)));
        }

        /** @param array<string,mixed>|null $item */
        private static function renderItemRow(string $index, ?array $item, int $nextSort): void
        {
            $id       = $item ? (int) $item['id'] : 0;
            $question = $item ? (string) $item['question'] : '';
            $answer   = $item ? (string) ($item['answer'] ?? '') : '';
            $sort     = $item ? (int) $item['sort_order'] : $nextSort;
            $status   = $item ? (string) $item['status'] : 'published';

            $idx = self::esc($index);

            echo '<div class="mfq-item" data-item-row>';
            echo '<input type="hidden" name="item_id[' . $idx . ']" value="' . $id . '">';

            echo '<div class="mfq-item-main">';
            echo '<div class="form-group"><label class="form-label">' . self::esc(self::t('question')) . '</label>';
            echo '<input class="form-control" type="text" name="item_question[' . $idx . ']" maxlength="500" value="' . self::esc($question) . '"></div>';
            echo '<div class="form-group"><label class="form-label">' . self::esc(self::t('answer')) . '</label>';
            echo '<textarea class="form-control mfq-answer" name="item_answer[' . $idx . ']" rows="3">' . self::esc($answer) . '</textarea></div>';
            echo '</div>';

            echo '<div class="mfq-item-side">';
            echo '<div class="form-group"><label class="form-label">' . self::esc(self::t('sort_order')) . '</label>';
            echo '<input class="form-control" type="number" min="0" max="99999" step="1" name="item_sort[' . $idx . ']" value="' . $sort . '"></div>';
            echo '<div class="form-group"><label class="form-label">' . self::esc(self::t('status')) . '</label>';
            echo '<select class="form-control" name="item_status[' . $idx . ']">';
            echo '<option value="published"' . ($status === 'published' ? ' selected' : '') . '>' . self::esc(self::t('published')) . '</option>';
            echo '<option value="draft"' . ($status === 'draft' ? ' selected' : '') . '>' . self::esc(self::t('draft')) . '</option>';
            echo '</select></div>';
            echo '<label class="mfq-check mfq-danger"><input type="checkbox" name="item_delete[' . $idx . ']" value="1"> ' . self::esc(self::t('remove_item')) . '</label>';
            echo '</div>';
            echo '</div>';
        }

        private static function renderEditorScript(int $nextSort, int $nextIndex): void
        {
            $template = '<div class="mfq-item" data-item-row>'
                . '<input type="hidden" name="item_id[__I__]" value="0">'
                . '<div class="mfq-item-main">'
                . '<div class="form-group"><label class="form-label">' . self::esc(self::t('question')) . '</label>'
                . '<input class="form-control" type="text" name="item_question[__I__]" maxlength="500" value=""></div>'
                . '<div class="form-group"><label class="form-label">' . self::esc(self::t('answer')) . '</label>'
                . '<textarea class="form-control mfq-answer" name="item_answer[__I__]" rows="3"></textarea></div>'
                . '</div>'
                . '<div class="mfq-item-side">'
                . '<div class="form-group"><label class="form-label">' . self::esc(self::t('sort_order')) . '</label>'
                . '<input class="form-control" type="number" min="0" max="99999" step="1" name="item_sort[__I__]" value="__S__"></div>'
                . '<div class="form-group"><label class="form-label">' . self::esc(self::t('status')) . '</label>'
                . '<select class="form-control" name="item_status[__I__]">'
                . '<option value="published">' . self::esc(self::t('published')) . '</option>'
                . '<option value="draft">' . self::esc(self::t('draft')) . '</option>'
                . '</select></div>'
                . '<label class="mfq-check mfq-danger"><input type="checkbox" name="item_delete[__I__]" value="1"> ' . self::esc(self::t('remove_item')) . '</label>'
                . '</div></div>';

            ?>
            <script>
            (function () {
                var box = document.getElementById('mfq-items');
                var add = document.getElementById('mfq-add-item');
                if (!box || !add) return;

                var next = <?= (int) max(1, $nextIndex) ?>;
                var sort = <?= (int) $nextSort ?>;
                var template = <?= json_encode($template, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

                add.addEventListener('click', function () {
                    var html = template.replace(/__I__/g, String(next)).replace(/__S__/g, String(sort));
                    var wrapper = document.createElement('div');
                    wrapper.innerHTML = html;
                    var row = wrapper.firstElementChild;
                    box.appendChild(row);
                    var input = row.querySelector('input[type="text"]');
                    if (input) input.focus();
                    next += 1;
                    sort += 10;
                });

                box.addEventListener('change', function (event) {
                    var checkbox = event.target;
                    if (!checkbox.matches('input[name^="item_delete"]')) return;
                    var row = checkbox.closest('[data-item-row]');
                    if (row) row.classList.toggle('is-removed', checkbox.checked);
                });

                document.querySelectorAll('.mfq-confirm').forEach(function (link) {
                    link.addEventListener('click', function (event) {
                        if (!window.confirm(link.getAttribute('data-confirm') || 'Are you sure?')) {
                            event.preventDefault();
                        }
                    });
                });
            })();
            </script>
            <?php
        }

        private static function renderSettings(): void
        {
            $csrf = \Core\Security::generateCsrfToken();
            $style = self::opt('style', 'default');

            echo '<form method="post" action="' . self::esc(self::adminUrl()) . '" class="mfq-form">';
            echo '<input type="hidden" name="mfq_action" value="save_settings">';
            echo '<input type="hidden" name="mfq_csrf" value="' . self::esc($csrf) . '">';

            echo '<div class="card mfq-card">';
            echo '<h2 class="mfq-card-title">' . self::esc(self::t('settings')) . '</h2>';

            echo '<div class="form-group"><label class="mfq-check"><input type="checkbox" name="default_open" value="1"' . (self::opt('default_open', '0') === '1' ? ' checked' : '') . '> <span>' . self::esc(self::t('default_open')) . '</span></label>';
            echo '<p class="mfq-help">' . self::esc(self::t('default_open_help')) . '</p></div>';

            echo '<div class="form-group"><label class="mfq-check"><input type="checkbox" name="schema" value="1"' . (self::opt('schema', '1') === '1' ? ' checked' : '') . '> <span>' . self::esc(self::t('schema')) . '</span></label>';
            echo '<p class="mfq-help">' . self::esc(self::t('schema_help')) . '</p></div>';

            echo '<div class="form-group"><label class="form-label" for="mfq-style">' . self::esc(self::t('style')) . '</label>';
            echo '<select class="form-control" id="mfq-style" name="style">';
            foreach (['default', 'boxed', 'minimal'] as $item) {
                echo '<option value="' . $item . '"' . ($style === $item ? ' selected' : '') . '>' . self::esc(self::t('style_' . $item)) . '</option>';
            }
            echo '</select>';
            echo '<p class="mfq-help">' . self::esc(self::t('style_help')) . '</p></div>';

            echo '<button type="submit" class="btn btn-primary">' . self::esc(self::t('save')) . '</button>';
            echo '</div>';
            echo '</form>';

            echo '<div class="card mfq-card">';
            echo '<h2 class="mfq-card-title">' . self::esc(self::t('usage')) . '</h2>';
            echo '<p>' . self::esc(self::t('usage_text')) . '</p>';
            echo '<div class="mfq-code-list">';
            echo '<code>[modo_faq id=""></code>';
            echo '<code>[modo_faq category=""]</code>';
            echo '<code>[modo_faq id="" limit="10"]</code>';
            echo '<code>&lt;?php echo modo_faq(\'\', [\'limit\' =&gt; 10]); ?&gt;</code>';
            echo '</div>';
            echo '<p class="mfq-help">' . self::esc(self::t('category_help')) . '</p>';
            echo '</div>';
        }

        private static function renderImport(): void
        {
            $csrf = \Core\Security::generateCsrfToken();

            echo '<div class="mfq-grid-2">';
            echo '<form method="post" action="' . self::esc(self::adminUrl()) . '" enctype="multipart/form-data" class="card mfq-card">';
            echo '<input type="hidden" name="mfq_action" value="import">';
            echo '<input type="hidden" name="mfq_csrf" value="' . self::esc($csrf) . '">';
            echo '<h2 class="mfq-card-title">' . self::esc(self::t('import')) . '</h2>';
            echo '<p class="mfq-help">' . self::esc(self::t('import_help')) . '</p>';
            echo '<div class="form-group"><label class="form-label" for="mfq-import-file">' . self::esc(self::t('import_file')) . '</label>';
            echo '<input class="form-control" id="mfq-import-file" type="file" name="mfq_import_file" accept="application/json,.json"></div>';
            echo '<div class="form-group"><label class="form-label" for="mfq-import-json">' . self::esc(self::t('import_paste')) . '</label>';
            echo '<textarea class="form-control" id="mfq-import-json" name="mfq_import_json" rows="10" spellcheck="false" placeholder="{ &quot;sets&quot;: [] }"></textarea></div>';
            echo '<div class="form-group"><label class="mfq-check"><input type="checkbox" name="mfq_import_replace" value="1" checked> <span>' . self::esc(self::t('import_replace')) . '</span></label>';
            echo '<p class="mfq-help">' . self::esc(self::t('import_replace_help')) . '</p></div>';
            echo '<button type="submit" class="btn btn-primary">' . self::esc(self::t('import')) . '</button>';
            echo '</form>';

            echo '<div class="card mfq-card">';
            echo '<h2 class="mfq-card-title">' . self::esc(self::t('export')) . '</h2>';
            echo '<p class="mfq-help">' . self::esc(self::t('export_help')) . '</p>';
            echo '<p><a class="btn btn-primary" href="' . self::esc(self::adminUrl(['faq_export' => 'all', 'csrf' => $csrf])) . '">' . self::esc(self::t('export_all')) . '</a></p>';

            $db = self::db();
            $sets = [];
            if ($db !== null) {
                try {
                    $sets = $db->query('SELECT id, slug, title FROM modo_faq_sets ORDER BY title, id')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                } catch (\Throwable $e) {
                    $sets = [];
                }
            }
            if ($sets !== []) {
                echo '<h3 class="mfq-subheading">' . self::esc(self::t('export_set')) . '</h3><ul class="mfq-export-list">';
                foreach ($sets as $set) {
                    echo '<li><span>' . self::esc((string) $set['title']) . '</span>';
                    echo '<a class="btn btn-secondary" href="' . self::esc(self::adminUrl(['faq_export' => (int) $set['id'], 'csrf' => $csrf])) . '">' . self::esc(self::t('export')) . '</a></li>';
                }
                echo '</ul>';
            }
            echo '</div>';
            echo '</div>';
        }

        // ---------------------------------------------------------------------
        // Frontend
        // ---------------------------------------------------------------------

        public static function filterContent(string $content): string
        {
            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                return $content;
            }
            if ($content === '' || stripos($content, '[modo_faq') === false) {
                return $content;
            }

            $result = preg_replace_callback('/\[modo_faq\b([^\]]*)\]/i', static function (array $matches): string {
                $attrs = self::parseAttributes((string) $matches[1]);
                $html  = self::renderShortcode($attrs);
                if ($html !== '') {
                    self::$rendered = true;
                }
                return $html;
            }, $content);

            return $result === null ? $content : $result;
        }

        /** @param array<string,string> $attrs */
        private static function renderShortcode(array $attrs): string
        {
            $args = self::normalizeArgs($attrs);

            if (isset($attrs['id']) && trim($attrs['id']) !== '') {
                return self::renderBySlug(trim($attrs['id']), $args);
            }
            if (isset($attrs['category']) && trim($attrs['category']) !== '') {
                return self::renderByCategory(trim($attrs['category']), $args);
            }

            return self::renderAll($args);
        }

        /** @param array<string,string> $attrs @return array<string,mixed> */
        private static function normalizeArgs(array $attrs): array
        {
            $open = self::opt('default_open', '0') === '1';
            if (isset($attrs['open'])) {
                $open = self::truthy($attrs['open']);
            }
            if (isset($attrs['default_open'])) {
                $open = self::truthy($attrs['default_open']);
            }

            $schema = self::opt('schema', '1') === '1';
            if (isset($attrs['schema'])) {
                $schema = self::truthy($attrs['schema']);
            }

            $style = self::opt('style', 'default');
            if (isset($attrs['style']) && in_array($attrs['style'], ['default', 'boxed', 'minimal'], true)) {
                $style = $attrs['style'];
            }

            $limit = 0;
            if (isset($attrs['limit']) && is_scalar($attrs['limit'])) {
                $limit = max(0, min(500, (int) $attrs['limit']));
            }

            $showTitle = true;
            if (isset($attrs['show_title'])) {
                $showTitle = self::truthy($attrs['show_title']);
            }

            $accordion = false;
            if (isset($attrs['accordion'])) {
                $accordion = self::truthy($attrs['accordion']);
            }

            return [
                'open'       => $open,
                'schema'     => $schema,
                'style'      => $style,
                'limit'      => $limit,
                'show_title' => $showTitle,
                'accordion'  => $accordion,
            ];
        }

        /** @param array<string,mixed> $args */
        public static function renderBySlug(string $slug, array $args = []): string
        {
            $args = self::normalizeArgs($args);
            $set  = self::findSet($slug);
            if ($set === null) {
                return '';
            }
            $limit = (int) ($args['limit'] ?? 0);
            $result = self::renderSet($set, $args, $limit > 0 ? $limit : null);
            if ($result['html'] !== '') {
                self::$rendered = true;
            }
            return $result['html'];
        }

        /** @param array<string,mixed> $args */
        public static function renderByCategory(string $category, array $args = []): string
        {
            $args = self::normalizeArgs($args);
            $sets = self::findSetsByCategory($category);
            if ($sets === []) {
                return '';
            }

            $remaining = (int) ($args['limit'] ?? 0);
            $remaining = $remaining > 0 ? $remaining : null;
            $html = '';

            foreach ($sets as $set) {
                if ($remaining !== null && $remaining <= 0) {
                    break;
                }
                $result = self::renderSet($set, $args, $remaining);
                $html .= $result['html'];
                if ($remaining !== null) {
                    $remaining -= $result['count'];
                }
            }

            if ($html !== '') {
                self::$rendered = true;
            }
            return $html;
        }

        /** @param array<string,mixed> $args */
        public static function renderAll(array $args = []): string
        {
            $args = self::normalizeArgs($args);
            $sets = self::allSets();
            if ($sets === []) {
                return '';
            }

            $remaining = (int) ($args['limit'] ?? 0);
            $remaining = $remaining > 0 ? $remaining : null;
            $html = '';

            foreach ($sets as $set) {
                if ($remaining !== null && $remaining <= 0) {
                    break;
                }
                $result = self::renderSet($set, $args, $remaining);
                $html .= $result['html'];
                if ($remaining !== null) {
                    $remaining -= $result['count'];
                }
            }

            if ($html !== '') {
                self::$rendered = true;
            }
            return $html;
        }

        /**
         * @param array<string,mixed> $set
         * @param array<string,mixed> $args
         * @return array{html:string,count:int}
         */
        private static function renderSet(array $set, array $args, ?int $limit): array
        {
            $items = self::itemsForSet((int) $set['id'], true);
            if ($limit !== null && $limit >= 0) {
                $items = array_slice($items, 0, $limit);
            }
            if ($items === []) {
                return ['html' => '', 'count' => 0];
            }

            $style = in_array((string) ($args['style'] ?? 'default'), ['default', 'boxed', 'minimal'], true)
                ? (string) $args['style']
                : 'default';

            $slug = self::slugify((string) ($set['slug'] ?? 'faq'));
            $base = 'modo-faq-' . ($slug !== '' ? $slug : 'set-' . (int) $set['id']);
            $id   = $base;
            $n    = 2;
            while (isset(self::$usedIds[$id])) {
                $id = $base . '-' . $n;
                $n++;
            }
            self::$usedIds[$id] = true;

            $title = trim((string) ($set['title'] ?? ''));
            $titleId = $id . '-title';
            $description = trim((string) ($set['description'] ?? ''));
            $showTitle = (bool) ($args['show_title'] ?? true);
            $open = (bool) ($args['open'] ?? false);
            $accordion = (bool) ($args['accordion'] ?? false);

            $class = 'modo-faq modo-faq--' . $style;
            $html  = '<section class="' . $class . '" id="' . self::esc($id) . '"'
                . ' data-modo-faq'
                . ($accordion ? ' data-modo-faq-accordion="true"' : '')
                . ' aria-label="' . self::esc($title !== '' ? $title : self::t('faq')) . '"'
                . ($showTitle && $title !== '' ? ' aria-labelledby="' . self::esc($titleId) . '"' : '')
                . '>';

            if ($showTitle && $title !== '') {
                $html .= '<h2 class="modo-faq__title" id="' . self::esc($titleId) . '">' . self::esc($title) . '</h2>';
            }
            if ($description !== '') {
                $html .= '<p class="modo-faq__description">' . self::esc($description) . '</p>';
            }

            $html .= '<div class="modo-faq__items">';

            $jsonItems = [];
            $count = 0;

            foreach ($items as $item) {
                $question = trim((string) ($item['question'] ?? ''));
                if ($question === '') {
                    continue;
                }

                $answer = self::sanitizeAnswer((string) ($item['answer'] ?? ''));
                $answerText = self::plainAnswer($answer);

                $html .= '<details class="modo-faq__item"' . ($open ? ' open' : '') . '>';
                $html .= '<summary class="modo-faq__question">'
                    . '<span class="modo-faq__question-text">' . self::esc($question) . '</span>'
                    . '<span class="modo-faq__marker" aria-hidden="true"></span>'
                    . '</summary>';
                $html .= '<div class="modo-faq__answer">' . $answer . '</div>';
                $html .= '</details>';

                if ($answerText !== '') {
                    $jsonItems[] = [
                        '@type'          => 'Question',
                        'name'           => $question,
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text'  => $answerText,
                        ],
                    ];
                }
                $count++;
            }

            $html .= '</div>';

            if ($count === 0) {
                return ['html' => '', 'count' => 0];
            }

            $setId = (int) $set['id'];
            $schemaEnabled = (bool) ($args['schema'] ?? true);
            if ($schemaEnabled && $jsonItems !== [] && !isset(self::$schemaPrinted[$setId])) {
                self::$schemaPrinted[$setId] = true;
                $schema = [
                    '@context'   => 'https://schema.org',
                    '@type'      => 'FAQPage',
                    'mainEntity' => $jsonItems,
                ];
                $json = json_encode(
                    $schema,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    | JSON_INVALID_UTF8_SUBSTITUTE
                );
                if ($json !== false) {
                    $html .= '<script type="application/ld+json">' . $json . '</script>';
                }
            }

            $html .= '</section>';

            return ['html' => $html, 'count' => $count];
        }

        // ---------------------------------------------------------------------
        // Zasoby
        // ---------------------------------------------------------------------

        private static function assetsUrl(): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            return $base . '/plugins/' . self::ID . '/assets';
        }

        public static function headAssets(): void
        {
            if (self::pageMayContain()) {
                self::emitCss();
            }
        }

        public static function footerAssets(): void
        {
            if (self::$rendered || self::pageMayContain()) {
                self::emitCss();
                if (self::$rendered) {
                    self::emitJs();
                }
            }
        }

        private static function pageMayContain(): bool
        {
            if (!class_exists('ThemeState')) {
                return false;
            }
            try {
                $content = (string) (\ThemeState::$currentPage['content'] ?? '');
            } catch (\Throwable $e) {
                return false;
            }
            return $content !== '' && stripos($content, '[modo_faq') !== false;
        }

        private static function emitCss(): void
        {
            if (self::$cssDone) {
                return;
            }
            self::$cssDone = true;
            $url = self::assetsUrl() . '/faq.css?v=' . self::VERSION;
            echo '<link rel="stylesheet" href="' . self::esc($url) . '">' . PHP_EOL;
        }

        private static function emitJs(): void
        {
            if (self::$jsDone) {
                return;
            }
            self::$jsDone = true;
            $url = self::assetsUrl() . '/faq.js?v=' . self::VERSION;
            echo '<script src="' . self::esc($url) . '" defer></script>' . PHP_EOL;
        }

        public static function adminAssets(): void
        {
            if (($_GET['id'] ?? '') !== self::ID) {
                return;
            }
            $url = self::assetsUrl() . '/admin.css?v=' . self::VERSION;
            echo '<link rel="stylesheet" href="' . self::esc($url) . '">' . PHP_EOL;
        }

        // ---------------------------------------------------------------------
        // Dane
        // ---------------------------------------------------------------------

        /** @return array<string,mixed>|null */
        private static function findSet(string $slug): ?array
        {
            $db = self::db();
            if ($db === null || trim($slug) === '') {
                return null;
            }

            try {
                if (ctype_digit($slug)) {
                    $stmt = $db->prepare('SELECT * FROM modo_faq_sets WHERE id = :id LIMIT 1');
                    $stmt->execute([':id' => (int) $slug]);
                } else {
                    $stmt = $db->prepare('SELECT * FROM modo_faq_sets WHERE slug = :slug COLLATE NOCASE LIMIT 1');
                    $stmt->execute([':slug' => $slug]);
                }
                return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        /** @return array<int,array<string,mixed>> */
        private static function allSets(): array
        {
            $db = self::db();
            if ($db === null) {
                return [];
            }
            try {
                return $db->query('SELECT * FROM modo_faq_sets ORDER BY title, id')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /** @return array<int,array<string,mixed>> */
        private static function findSetsByCategory(string $category): array
        {
            $category = trim($category);
            if ($category === '' || in_array(strtolower($category), ['all', '*'], true)) {
                return self::allSets();
            }

            $db = self::db();
            if ($db === null) {
                return [];
            }

            try {
                $stmt = $db->prepare('SELECT * FROM modo_faq_sets
                    WHERE slug = :slug COLLATE NOCASE OR title LIKE :like COLLATE NOCASE
                    ORDER BY title, id LIMIT 50');
                $stmt->execute([':slug' => $category, ':like' => '%' . $category . '%']);
                return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /** @return array<int,array<string,mixed>> */
        private static function itemsForSet(int $setId, bool $publishedOnly): array
        {
            $db = self::db();
            if ($db === null || $setId <= 0) {
                return [];
            }

            try {
                $sql = 'SELECT * FROM modo_faq_items WHERE set_id = :sid';
                if ($publishedOnly) {
                    $sql .= " AND status = 'published'";
                }
                $sql .= ' ORDER BY sort_order ASC, id ASC';
                $stmt = $db->prepare($sql);
                $stmt->execute([':sid' => $setId]);
                return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        // ---------------------------------------------------------------------
        // Sanityzacja
        // ---------------------------------------------------------------------

        private static function sanitizeAnswer(string $html): string
        {
            if (function_exists('mb_check_encoding') && !mb_check_encoding($html, 'UTF-8')) {
                $html = (string) mb_convert_encoding($html, 'UTF-8', 'UTF-8');
            }
            $html = trim($html);
            if ($html === '') {
                return '';
            }

            if (class_exists('\DOMDocument') && extension_loaded('dom')) {
                $previous = libxml_use_internal_errors(true);
                try {
                    $doc = new \DOMDocument('1.0', 'UTF-8');
                    $wrapped = '<?xml encoding="UTF-8"><div id="mfq-root">' . $html . '</div>';
                    $loaded = $doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);

                    if ($loaded) {
                        $root = $doc->getElementsByTagName('div')->item(0);
                        if ($root !== null) {
                            $out = '';
                            foreach ($root->childNodes as $child) {
                                $out .= self::sanitizeNode($child);
                            }
                            return trim($out);
                        }
                    }
                } catch (\Throwable $e) {
                    libxml_use_internal_errors($previous);
                }
            }

            // Fallback for hosts without the DOM extension.
            $allowed = '<' . implode('><', self::$allowedTags) . '>';
            $clean = strip_tags($html, $allowed);
            $clean = (string) preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
            $clean = (string) preg_replace('/(?:javascript|vbscript|data)\s*:/i', '', $clean);
            return trim($clean);
        }

        private static function sanitizeNode(\DOMNode $node): string
        {
            if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
                return htmlspecialchars((string) $node->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }

            $tag = strtolower($node->nodeName);
            if (in_array($tag, [
                'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template',
                'form', 'input', 'button', 'textarea', 'select', 'option', 'link', 'meta', 'base',
            ], true)) {
                return '';
            }

            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= self::sanitizeNode($child);
            }

            if ($tag === 'br') {
                return '<br>';
            }
            if (!in_array($tag, self::$allowedTags, true)) {
                return $inner;
            }

            $attrs = '';
            if ($tag === 'a') {
                $href  = trim((string) $node->getAttribute('href'));
                $title = trim((string) $node->getAttribute('title'));
                $href  = self::safeHref($href);

                if ($href !== '') {
                    $attrs .= ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                }
                if ($title !== '') {
                    $attrs .= ' title="' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                }
                if ($href !== '' && preg_match('#^https?://#i', $href)) {
                    $attrs .= ' rel="noopener noreferrer nofollow"';
                    if (strtolower(trim((string) $node->getAttribute('target'))) === '_blank') {
                        $attrs .= ' target="_blank"';
                    }
                }
            }

            return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
        }

        private static function safeHref(string $href): string
        {
            $href = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $href));
            if ($href === '') {
                return '';
            }
            if (preg_match('/^(?:javascript|vbscript|data)\s*:/i', $href)) {
                return '';
            }
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
                return preg_match('#^(?:https?|mailto|tel):#i', $href) ? $href : '';
            }
            return $href;
        }

        private static function plainAnswer(string $html): string
        {
            $text = (string) preg_replace('/<(\/?(?:p|br|li|ul|ol|h3|h4|blockquote|pre))[^>]*>/i', ' ', $html);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = (string) preg_replace('/\s+/u', ' ', $text);
            return trim($text);
        }

        // ---------------------------------------------------------------------
        // Pomocnicze
        // ---------------------------------------------------------------------

        private static function plainText(string $value, int $maxLength): string
        {
            if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
                $value = (string) mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            }
            $value = strip_tags($value);
            $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
            $value = trim($value);
            if (function_exists('mb_substr')) {
                $value = mb_substr($value, 0, $maxLength, 'UTF-8');
            } else {
                $value = substr($value, 0, $maxLength);
            }
            return $value;
        }

        private static function slugify(string $text): string
        {
            if (class_exists('\Core\Slug')) {
                return \Core\Slug::slugify($text, 'faq');
            }

            $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
            $map = [
                'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
                'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
                'Ą' => 'a', 'Ć' => 'c', 'Ę' => 'e', 'Ł' => 'l', 'Ń' => 'n',
                'Ó' => 'o', 'Ś' => 's', 'Ź' => 'z', 'Ż' => 'z',
                'ß' => 'ss', 'æ' => 'ae', 'ø' => 'o', 'å' => 'a',
            ];
            $text = strtr($text, $map);
            $text = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $text) : $text;
            $text = strtolower($text);
            $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
            $text = trim($text, '-');
            return $text !== '' ? $text : 'faq';
        }

        private static function uniqueSetSlug(string $slug, int $ignoreId): string
        {
            $db = self::db();
            $base = self::slugify($slug);
            $candidate = $base;
            $i = 2;

            while ($db !== null) {
                try {
                    $stmt = $db->prepare('SELECT id FROM modo_faq_sets WHERE slug = :s AND id <> :id LIMIT 1');
                    $stmt->execute([':s' => $candidate, ':id' => $ignoreId]);
                    if ($stmt->fetchColumn() === false) {
                        break;
                    }
                } catch (\Throwable $e) {
                    break;
                }
                $candidate = $base . '-' . $i;
                $i++;
            }

            return $candidate;
        }

        /** @return array<string,string> */
        private static function parseAttributes(string $raw): array
        {
            $attrs = [];
            if (preg_match_all(
                '/([a-zA-Z_][a-zA-Z0-9_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/',
                $raw,
                $matches,
                PREG_SET_ORDER
            )) {
                foreach ($matches as $match) {
                    $key = strtolower((string) $match[1]);
                    $value = $match[2] ?? '';
                    if ($value === '') {
                        $value = $match[3] ?? '';
                    }
                    if ($value === '') {
                        $value = $match[4] ?? '';
                    }
                    $attrs[$key] = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            return $attrs;
        }

        /** @param mixed $value */
        private static function truthy($value): bool
        {
            if (is_bool($value)) {
                return $value;
            }
            if (!is_scalar($value)) {
                return false;
            }
            return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
        }

        private static function queryString(string $key, string $default = ''): string
        {
            $value = $_GET[$key] ?? $default;
            return is_scalar($value) ? (string) $value : $default;
        }

        private static function queryInt(string $key, int $default = 0): int
        {
            $value = $_GET[$key] ?? $default;
            return is_scalar($value) ? (int) $value : $default;
        }

        /** @param array<string,mixed> $params */
        private static function adminUrl(array $params = []): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            return $base . '/admin/plugins.php?' . http_build_query(array_merge(['id' => self::ID], $params), '', '&', PHP_QUERY_RFC3986);
        }

        /** @param array<string,mixed> $params */
        private static function redirectError(array $params, string $code): void
        {
            self::redirect(self::adminUrl(array_merge($params, ['mfq_err' => $code])));
        }

        private static function redirect(string $url): void
        {
            if (!headers_sent()) {
                header('Location: ' . $url, true, 303);
            }
            exit;
        }

        private static function esc(string $value): string
        {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        private static function loadLanguage(): void
        {
            $locale = 'pl';
            if (class_exists('\Core\I18n')) {
                $locale = (defined('IN_ADMIN') && IN_ADMIN === true)
                    ? \Core\I18n::getAdminLocale()
                    : \Core\I18n::getLocale();
            }
            $locale = substr(strtolower($locale), 0, 2);
            self::$language = in_array($locale, ['pl', 'en'], true) ? $locale : 'pl';

            $file = __DIR__ . '/assets/lang/' . self::$language . '.php';
            if (is_file($file)) {
                $dict = include $file;
                self::$dictionary = is_array($dict) ? $dict : [];
            } else {
                self::$dictionary = [];
            }
        }

        public static function t(string $key): string
        {
            if (self::$dictionary === null) {
                self::loadLanguage();
            }
            return (string) (self::$dictionary[$key] ?? $key);
        }
    }

    if (!function_exists('modo_faq')) {
        /**
         * Template helper: renders an FAQ set by slug (or all sets when empty).
         *
         * @param array<string,mixed> $args
         */
        function modo_faq(string $slug, array $args = []): string
        {
            if (trim($slug) === '') {
                return ModoFaq::renderAll($args);
            }
            return ModoFaq::renderBySlug($slug, $args);
        }
    }

    ModoFaq::init();
}
