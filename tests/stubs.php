<?php

declare(strict_types=1);

const SBS_TEST_SUITE = true;

function ensure_wordpress_stubs(): void
{
    if (!function_exists('fastcgi_finish_request')) {
        function fastcgi_finish_request(): bool
        {
            return true;
        }
    }

    if (!function_exists('add_action')) {
        function add_action(string $tag, callable|string $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['test_registered_actions'][$tag][] = [
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
    }

    if (!function_exists('do_action')) {
        function do_action(string $tag, mixed ...$args): void
        {
            $GLOBALS['test_fired_actions'][$tag][] = $args;
        }
    }
}

function ensure_wordpress_filter_stubs(): void
{
    if (!function_exists('add_filter')) {
        function add_filter(string $tag, callable|string $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['test_registered_filters'][$tag][] = [
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
    }
}

function ensure_acf_stubs(): void
{
    if (!function_exists('acf_get_field_groups')) {
        /**
         * @return array<int, mixed>
         */
        function acf_get_field_groups(): array
        {
            $groups = $GLOBALS['test_acf_field_groups'] ?? [];
            return is_array($groups) ? array_values($groups) : [];
        }
    }

    if (!function_exists('pll_get_post_translations')) {
        /**
         * @return array<string, int>
         */
        function pll_get_post_translations(int $postId): array
        {
            $map = $GLOBALS['test_pll_translations'] ?? [];
            if (is_array($map) && isset($map[$postId]) && is_array($map[$postId])) {
                /** @var array<string, int> $translations */
                $translations = $map[$postId];
                return $translations;
            }
            return [];
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $option, mixed $default = false): mixed
        {
            $options = $GLOBALS['test_wp_options'] ?? [];
            if (is_array($options) && array_key_exists($option, $options)) {
                return $options[$option];
            }
            return $default;
        }
    }

    if (!function_exists('update_option')) {
        function update_option(string $option, mixed $value, bool $autoload = true): bool
        {
            $GLOBALS['test_wp_options'][$option] = $value;
            return $autoload;
        }
    }
}

function ensure_post_stubs(): void
{
    if (!function_exists('get_post')) {
        function get_post(int $postId): ?object
        {
            $posts = $GLOBALS['test_posts'] ?? [];
            if (is_array($posts) && isset($posts[$postId]) && is_object($posts[$postId])) {
                return $posts[$postId];
            }
            return null;
        }
    }
}

function ensure_telemetry_stubs(): void
{
    if (!function_exists('is_user_logged_in')) {
        function is_user_logged_in(): bool
        {
            return (bool) ($GLOBALS['test_is_user_logged_in'] ?? false);
        }
    }

    if (!function_exists('wp_doing_ajax')) {
        function wp_doing_ajax(): bool
        {
            return (bool) ($GLOBALS['test_wp_doing_ajax'] ?? false);
        }
    }

    if (!function_exists('wp_is_json_request')) {
        function wp_is_json_request(): bool
        {
            return (bool) ($GLOBALS['test_wp_is_json_request'] ?? false);
        }
    }
}

function ensure_duplicator_stubs(): void
{
    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability, ?int $objectId = null): bool
        {
            $caps = $GLOBALS['test_user_caps'] ?? [];
            if (!is_array($caps)) {
                return false;
            }
            $key = $objectId !== null ? $capability . ':' . $objectId : $capability;
            return (bool) ($caps[$key] ?? $caps[$capability] ?? false);
        }
    }

    if (!function_exists('admin_url')) {
        function admin_url(string $path = ''): string
        {
            return 'https://example.com/wp-admin/' . ltrim($path, '/');
        }
    }

    if (!function_exists('wp_nonce_url')) {
        function wp_nonce_url(string $actionUrl, string $action = '-1'): string
        {
            return $actionUrl . '&amp;_wpnonce=nonce_' . $action;
        }
    }

    if (!function_exists('check_admin_referer')) {
        function check_admin_referer(string $action = '-1'): bool
        {
            return (bool) ($GLOBALS['test_valid_nonce'][$action] ?? false);
        }
    }

    if (!function_exists('get_post')) {
        function get_post(int $postId): ?object
        {
            $posts = $GLOBALS['test_posts'] ?? [];
            if (is_array($posts) && isset($posts[$postId]) && is_object($posts[$postId])) {
                return $posts[$postId];
            }
            return null;
        }
    }

    if (!function_exists('wp_insert_post')) {
        /**
         * @param array<string, mixed> $postarr
         */
        function wp_insert_post(array $postarr): int
        {
            $GLOBALS['test_inserted_posts'][] = $postarr;
            return (int) ($GLOBALS['test_next_insert_id'] ?? 100);
        }
    }

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['test_current_user_id'] ?? 1);
        }
    }

    if (!function_exists('get_object_taxonomies')) {
        function get_object_taxonomies(string $objectType): mixed
        {
            return $GLOBALS['test_object_taxonomies'][$objectType] ?? [];
        }
    }

    if (!function_exists('wp_get_object_terms')) {
        /**
         * @param array<string, mixed> $args
         */
        function wp_get_object_terms(int $objectIds, string $taxonomies, array $args = []): mixed
        {
            $terms = $GLOBALS['test_object_terms'][$objectIds][$taxonomies] ?? [];
            return $args !== [] ? $terms : [];
        }
    }

    if (!function_exists('wp_set_object_terms')) {
        /**
         * @param array<int, mixed> $terms
         * @return array<int, mixed>
         */
        function wp_set_object_terms(int $objectId, array $terms, string $taxonomy, bool $append = false): array
        {
            $GLOBALS['test_set_terms'][] = [
                'object_id' => $objectId,
                'terms' => $terms,
                'taxonomy' => $taxonomy,
                'append' => $append,
            ];
            return $terms;
        }
    }

    if (!function_exists('get_post_meta')) {
        function get_post_meta(int $postId): mixed
        {
            return $GLOBALS['test_post_meta'][$postId] ?? [];
        }
    }

    if (!function_exists('add_post_meta')) {
        function add_post_meta(int $postId, mixed $metaKey, mixed $metaValue): int
        {
            $GLOBALS['test_added_post_meta'][] = [
                'post_id' => $postId,
                'meta_key' => $metaKey,
                'meta_value' => $metaValue,
            ];
            return 1;
        }
    }

    if (!function_exists('maybe_unserialize')) {
        function maybe_unserialize(mixed $data): mixed
        {
            if (is_string($data) && str_starts_with($data, 'a:')) {
                return @unserialize($data);
            }
            return $data;
        }
    }

    if (!function_exists('wp_slash')) {
        function wp_slash(mixed $value): mixed
        {
            if (is_array($value)) {
                return array_map('wp_slash', $value);
            }
            if (is_string($value)) {
                return addslashes($value);
            }
            return $value;
        }
    }

    if (!function_exists('wp_safe_redirect') && empty($GLOBALS['test_skip_wp_safe_redirect'])) {
        function wp_safe_redirect(string $location): bool
        {
            $GLOBALS['test_redirect_location'] = $location;
            if (!empty($GLOBALS['test_throw_on_redirect'])) {
                throw new \RuntimeException('Redirected via safe redirect: ' . $location);
            }
            return true;
        }
    }

    if (!function_exists('wp_redirect')) {
        function wp_redirect(string $location): bool
        {
            $GLOBALS['test_redirect_location'] = $location;
            if (!empty($GLOBALS['test_throw_on_redirect'])) {
                throw new \RuntimeException('Redirected via redirect: ' . $location);
            }
            return true;
        }
    }

    if (!function_exists('wp_die')) {
        /**
         * @param array<string, mixed> $args
         */
        function wp_die(string $message = '', string $title = '', array $args = []): void
        {
            $GLOBALS['test_wp_die_calls'][] = [
                'message' => $message,
                'title' => $title,
                'args' => $args,
            ];
        }
    }
}

function ensure_cleanup_stubs(): void
{
    ensure_acf_stubs();

    if (!function_exists('remove_action')) {
        /**
         * @param callable|array<int, mixed>|string $callback
         */
        function remove_action(string $tag, callable|array|string $callback, int $priority = 10): bool
        {
            $GLOBALS['test_removed_actions'][$tag][] = [
                'callback' => $callback,
                'priority' => $priority,
            ];
            return true;
        }
    }

    if (!function_exists('remove_filter')) {
        function remove_filter(string $tag, callable|string $callback, int $priority = 10): bool
        {
            $GLOBALS['test_removed_filters'][$tag][] = [
                'callback' => $callback,
                'priority' => $priority,
            ];
            return true;
        }
    }

    if (!function_exists('is_admin')) {
        function is_admin(): bool
        {
            return (bool) ($GLOBALS['test_is_admin'] ?? false);
        }
    }

    if (!function_exists('wp_deregister_script')) {
        function wp_deregister_script(string $handle): void
        {
            $GLOBALS['test_deregistered_scripts'][] = $handle;
        }
    }
}

function ensure_transliterator_stubs(): void
{
    if (!function_exists('get_locale')) {
        function get_locale(): string
        {
            $locale = $GLOBALS['test_wp_locale'] ?? 'en_US';
            return is_string($locale) ? $locale : 'en_US';
        }
    }

    if (!function_exists('remove_accents')) {
        function remove_accents(string $text): string
        {
            return strtr($text, [
                'ą' => 'a',
                'ć' => 'c',
                'ę' => 'e',
                'ł' => 'l',
                'ń' => 'n',
                'ó' => 'o',
                'ś' => 's',
                'ź' => 'z',
                'ż' => 'z',
                'Ą' => 'A',
                'Ć' => 'C',
                'Ę' => 'E',
                'Ł' => 'L',
                'Ń' => 'N',
                'Ó' => 'O',
                'Ś' => 'S',
                'Ź' => 'Z',
                'Ż' => 'Z',
                'ä' => 'a',
                'ö' => 'o',
                'ü' => 'u',
                'ß' => 'ss',
            ]);
        }
    }
}

function ensure_youtube_stubs(): void
{
    if (!function_exists('get_docker_secret')) {
        function get_docker_secret(string $name, string $default = ''): string
        {
            $secrets = $GLOBALS['test_docker_secrets'] ?? [];
            if (is_array($secrets) && isset($secrets[$name]) && is_string($secrets[$name])) {
                return $secrets[$name];
            }
            return $default;
        }
    }

    if (!function_exists('get_transient')) {
        function get_transient(string $transient): mixed
        {
            return $GLOBALS['test_transients'][$transient] ?? false;
        }
    }

    if (!function_exists('set_transient')) {
        function set_transient(string $transient, mixed $value, int $expiration = 0): bool
        {
            $GLOBALS['test_transients'][$transient] = $value;
            $GLOBALS['test_transient_expirations'][$transient] = $expiration;
            return true;
        }
    }

    if (!function_exists('wp_remote_get')) {
        /**
         * @param array<string, mixed> $args
         */
        function wp_remote_get(string $url, array $args = []): mixed
        {
            $GLOBALS['test_remote_get_calls'][] = ['url' => $url, 'args' => $args];
            return $GLOBALS['test_remote_get_response'] ?? ['body' => ''];
        }
    }

    if (!function_exists('is_wp_error')) {
        function is_wp_error(mixed $thing): bool
        {
            return is_array($thing) && !empty($thing['wp_error']);
        }
    }

    if (!function_exists('wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body(mixed $response): string
        {
            if (is_array($response) && isset($response['body']) && is_string($response['body'])) {
                return $response['body'];
            }
            return '';
        }
    }

    if (!function_exists('add_shortcode')) {
        function add_shortcode(string $tag, callable $callback): void
        {
            $GLOBALS['test_registered_shortcodes'][$tag] = $callback;
        }
    }
}

function ensure_reading_time_stubs(): void
{
    if (!function_exists('strip_shortcodes')) {
        function strip_shortcodes(string $content): string
        {
            return (string) preg_replace('/\[\/?[a-zA-Z0-9_-]+[^\]]*\]/', '', $content);
        }
    }

    if (!function_exists('get_the_ID')) {
        function get_the_ID(): int|false
        {
            $id = $GLOBALS['test_current_post_id'] ?? false;
            return is_int($id) ? $id : false;
        }
    }

    if (!function_exists('get_post_field')) {
        function get_post_field(string $field, int $postId): string
        {
            $fields = $GLOBALS['test_post_fields'][$postId][$field] ?? '';
            return is_string($fields) ? $fields : '';
        }
    }

    if (!function_exists('add_shortcode')) {
        function add_shortcode(string $tag, callable $callback): void
        {
            $GLOBALS['test_registered_shortcodes'][$tag] = $callback;
        }
    }
}

function ensure_snippets_stubs(): void
{
    ensure_wordpress_stubs();
    ensure_telemetry_stubs();

    if (!function_exists('wp_deregister_script')) {
        function wp_deregister_script(string $handle): void
        {
            $GLOBALS['test_deregistered_scripts'][] = $handle;
        }
    }

    if (!function_exists('wp_get_current_user')) {
        function wp_get_current_user(): object
        {
            $user = $GLOBALS['test_current_user'] ?? null;
            return is_object($user) ? $user : (object) ['roles' => []];
        }
    }

    if (!function_exists('wp_is_mobile')) {
        function wp_is_mobile(): bool
        {
            return (bool) ($GLOBALS['test_wp_is_mobile'] ?? false);
        }
    }

    if (!function_exists('is_front_page')) {
        function is_front_page(): bool
        {
            return (bool) ($GLOBALS['test_is_front_page'] ?? false);
        }
    }

    if (!function_exists('is_home')) {
        function is_home(): bool
        {
            return (bool) ($GLOBALS['test_is_home'] ?? false);
        }
    }

    if (!function_exists('is_page')) {
        function is_page(mixed $page = ''): bool
        {
            $GLOBALS['test_last_is_page_arg'] = $page;
            $val = $GLOBALS['test_is_page'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($page);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_single')) {
        function is_single(mixed $post = ''): bool
        {
            $GLOBALS['test_last_is_single_arg'] = $post;
            $val = $GLOBALS['test_is_single'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($post);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_singular')) {
        function is_singular(mixed $postTypes = ''): bool
        {
            $GLOBALS['test_last_is_singular_arg'] = $postTypes;
            $val = $GLOBALS['test_is_singular'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($postTypes);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_archive')) {
        function is_archive(): bool
        {
            return (bool) ($GLOBALS['test_is_archive'] ?? false);
        }
    }

    if (!function_exists('is_post_type_archive')) {
        function is_post_type_archive(mixed $postTypes = ''): bool
        {
            $GLOBALS['test_last_is_post_type_archive_arg'] = $postTypes;
            $val = $GLOBALS['test_is_post_type_archive'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($postTypes);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_category')) {
        function is_category(mixed $category = ''): bool
        {
            $GLOBALS['test_last_is_category_arg'] = $category;
            $val = $GLOBALS['test_is_category'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($category);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_tag')) {
        function is_tag(mixed $tag = ''): bool
        {
            $GLOBALS['test_last_is_tag_arg'] = $tag;
            $val = $GLOBALS['test_is_tag'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($tag);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('is_tax')) {
        function is_tax(mixed $taxonomy = '', mixed $term = ''): bool
        {
            $GLOBALS['test_last_is_tax_args'] = [$taxonomy, $term];
            $val = $GLOBALS['test_is_tax'] ?? false;
            if (is_callable($val)) {
                return (bool) $val($taxonomy, $term);
            }
            return (bool) $val;
        }
    }

    if (!function_exists('wp_dequeue_style')) {
        function wp_dequeue_style(string $handle): void
        {
            $GLOBALS['test_dequeued_styles'][] = $handle;
        }
    }

    if (!function_exists('wp_deregister_style')) {
        function wp_deregister_style(string $handle): void
        {
            $GLOBALS['test_deregistered_styles'][] = $handle;
        }
    }

    if (!function_exists('wp_dequeue_script')) {
        function wp_dequeue_script(string $handle): void
        {
            $GLOBALS['test_dequeued_scripts'][] = $handle;
        }
    }

    if (!function_exists('get_queried_object')) {
        function get_queried_object(): mixed
        {
            return $GLOBALS['test_queried_object'] ?? false;
        }
    }

    if (!function_exists('get_field')) {
        function get_field(string $selector, mixed $postId = false, bool $formatValue = true): mixed
        {
            $GLOBALS['test_last_get_field_args'] = [$selector, $postId, $formatValue];
            $fields = $GLOBALS['test_acf_fields'] ?? [];
            if (is_array($fields) && array_key_exists($selector, $fields)) {
                return $fields[$selector];
            }
            return false;
        }
    }
}

function ensure_admin_control_stubs(): void
{
    ensure_wordpress_stubs();
    ensure_wordpress_filter_stubs();
    ensure_cleanup_stubs();
    ensure_telemetry_stubs();
    ensure_duplicator_stubs();
    ensure_snippets_stubs();

    if (!function_exists('wp_get_current_user')) {
        function wp_get_current_user(): object
        {
            $user = $GLOBALS['test_current_user'] ?? null;
            return is_object($user) ? $user : (object) ['roles' => []];
        }
    }

    if (!function_exists('get_userdata')) {
        function get_userdata(int $userId): ?object
        {
            $users = $GLOBALS['test_userdata'] ?? [];
            if (is_array($users) && isset($users[$userId]) && is_object($users[$userId])) {
                return $users[$userId];
            }
            return null;
        }
    }

    if (!function_exists('get_user_by')) {
        function get_user_by(string $field, string|int $value): ?object
        {
            $user = $GLOBALS['test_user_by'][$field][$value] ?? null;
            return is_object($user) ? $user : null;
        }
    }

    if (!function_exists('get_users')) {
        /**
         * @param array<string, mixed> $args
         * @return list<object>
         */
        function get_users(array $args): array
        {
            $users = $GLOBALS['test_users_list'] ?? [];
            return is_array($users) ? array_values($users) : [];
        }
    }

    if (!function_exists('get_current_screen')) {
        function get_current_screen(): ?object
        {
            $screen = $GLOBALS['test_current_screen'] ?? null;
            return is_object($screen) ? $screen : null;
        }
    }

    if (!function_exists('remove_menu_page')) {
        function remove_menu_page(string $menuSlug): void
        {
            $GLOBALS['test_removed_menu_pages'][] = $menuSlug;
            if (isset($GLOBALS['menu']) && is_array($GLOBALS['menu'])) {
                foreach ($GLOBALS['menu'] as $idx => $item) {
                    if (is_array($item) && isset($item[2]) && $item[2] === $menuSlug) {
                        unset($GLOBALS['menu'][$idx]);
                    }
                }
            }
        }
    }

    if (!function_exists('remove_submenu_page')) {
        function remove_submenu_page(string $menuSlug, string $submenuSlug): void
        {
            $GLOBALS['test_removed_submenu_pages'][] = [$menuSlug, $submenuSlug];
            if (isset($GLOBALS['submenu'][$menuSlug]) && is_array($GLOBALS['submenu'][$menuSlug])) {
                foreach ($GLOBALS['submenu'][$menuSlug] as $idx => $item) {
                    if (isset($item[2]) && $item[2] === $submenuSlug) {
                        unset($GLOBALS['submenu'][$menuSlug][$idx]);
                    }
                }
                $GLOBALS['submenu'][$menuSlug] = array_values($GLOBALS['submenu'][$menuSlug]);
            }
        }
    }

    if (!function_exists('add_menu_page')) {
        function add_menu_page(
            string $pageTitle,
            string $menuTitle,
            string $capability,
            string $menuSlug,
            callable|string $callback = '',
            string $iconUrl = '',
            int|float|null $position = null
        ): string {
            $GLOBALS['test_added_menu_pages'][] = [
                'page_title' => $pageTitle,
                'menu_title' => $menuTitle,
                'capability' => $capability,
                'menu_slug' => $menuSlug,
                'callback' => $callback,
                'icon_url' => $iconUrl,
                'position' => $position,
            ];
            return 'hook_' . $menuSlug;
        }
    }

    if (!function_exists('add_submenu_page')) {
        function add_submenu_page(
            string $parentSlug,
            string $pageTitle,
            string $menuTitle,
            string $capability,
            string $menuSlug,
            callable|string|null $callback = null,
            int|float|null $position = null
        ): string {
            if (!isset($GLOBALS['submenu'][$parentSlug])) {
                $GLOBALS['submenu'][$parentSlug][] = [$parentSlug, $capability, $parentSlug, $parentSlug];
            }
            $GLOBALS['submenu'][$parentSlug][] = [$menuTitle, $capability, $menuSlug, $pageTitle];
            $GLOBALS['test_added_submenu_pages'][] = [
                'parent_slug' => $parentSlug,
                'page_title' => $pageTitle,
                'menu_title' => $menuTitle,
                'capability' => $capability,
                'menu_slug' => $menuSlug,
                'callback' => $callback,
                'position' => $position,
            ];
            return 'subhook_' . $menuSlug;
        }
    }

    if (!function_exists('remove_meta_box')) {
        function remove_meta_box(string $id, string|object $screen, string $context): void
        {
            $GLOBALS['test_removed_meta_boxes'][] = [$id, $screen, $context];
        }
    }

    if (!function_exists('wp_add_dashboard_widget')) {
        function wp_add_dashboard_widget(string $widgetId, string $widgetName, callable $callback): void
        {
            $GLOBALS['test_dashboard_widgets'][$widgetId] = [
                'name' => $widgetName,
                'callback' => $callback,
            ];
        }
    }

    if (!function_exists('wp_doing_cron')) {
        function wp_doing_cron(): bool
        {
            return (bool) ($GLOBALS['test_wp_doing_cron'] ?? false);
        }
    }

    if (!function_exists('status_header')) {
        function status_header(int $code): void
        {
            $GLOBALS['test_status_header'] = $code;
        }
    }

    if (!function_exists('nocache_headers')) {
        function nocache_headers(): void
        {
            $GLOBALS['test_nocache_headers_called'] = true;
        }
    }

    if (!function_exists('get_queried_object_id')) {
        function get_queried_object_id(): int
        {
            return (int) ($GLOBALS['test_queried_object_id'] ?? 0);
        }
    }

    if (!function_exists('home_url')) {
        function home_url(string $path = ''): string
        {
            return 'https://example.com' . $path;
        }
    }

    if (!function_exists('is_author')) {
        function is_author(mixed $author = ''): bool
        {
            return (bool) ($GLOBALS['test_is_author'] ?? false);
        }
    }

    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
        {
            $meta = $GLOBALS['test_user_meta'][$userId] ?? [];
            if ($key === '') {
                return $meta;
            }
            if ($single) {
                return $meta[$key] ?? '';
            }
            return isset($meta[$key]) ? [$meta[$key]] : [];
        }
    }

    if (!function_exists('remove_post_type_support')) {
        function remove_post_type_support(string $postType, string $feature): void
        {
            $GLOBALS['test_removed_post_type_supports'][] = [$postType, $feature];
        }
    }

    if (!function_exists('remove_all_actions')) {
        function remove_all_actions(string $tag, int|false $priority = false): void
        {
            $GLOBALS['test_removed_all_actions'][] = [$tag, $priority];
        }
    }

    if (!function_exists('get_post_types')) {
        /**
         * @return array<string, string>
         */
        function get_post_types(): array
        {
            /** @var array<string, string> $types */
            $types = $GLOBALS['test_post_types'] ?? ['post' => 'post', 'page' => 'page'];
            return $types;
        }
    }

    if (!function_exists('esc_url')) {
        function esc_url(string $url): string
        {
            return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        }
    }

    if (!function_exists('number_format_i18n')) {
        function number_format_i18n(int|float $number, int $decimals = 0): string
        {
            return number_format((float) $number, $decimals);
        }
    }

    if (!function_exists('_nx')) {
        function _nx(
            string $single,
            string $plural,
            int|float $number,
            string $context,
            string $domain = 'default'
        ): string {
            return $number === 1 ? $single : $plural;
        }
    }

    if (!function_exists('get_posts')) {
        /**
         * @param array<string, mixed> $args
         * @return list<object>
         */
        function get_posts(array $args): array
        {
            $posts = $GLOBALS['test_get_posts'] ?? [];
            return is_array($posts) ? array_values($posts) : [];
        }
    }

    if (!function_exists('get_page_by_path')) {
        function get_page_by_path(string $pagePath, string $output = 'OBJECT', mixed $postType = 'page'): ?object
        {
            $page = $GLOBALS['test_page_by_path'][$pagePath] ?? null;
            return is_object($page) ? $page : null;
        }
    }
}
