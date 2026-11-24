<?php
declare(strict_types=1);

namespace Vie\Frontend;

final class PublicAssets
{
    /** Entry Vue của request hiện tại (null = trang này không mount app khách). */
    private static ?string $vueEntry = null;

    public static function register(): void
    {
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('litespeed_optm', [self::class, 'bypassLiteSpeedOptimization']);
    }

    /**
     * Trang có Vue app: tắt UCSS / CCSS / CSS-combine và JS defer-delay-combine
     * của LiteSpeed Cache cho đúng request đó.
     *
     * UCSS chỉ giữ selector NHÌN THẤY được trong HTML do server render. Toàn bộ UI
     * đặt phòng (.vh-*, .p-* của PrimeVue) chỉ tồn tại sau khi khách bấm chọn phòng
     * → bộ sinh UCSS không thấy nên cắt sạch, tới bước "Liên hệ đặt phòng" là mất
     * CSS/layout. Đây là hạn chế được LiteSpeed ghi rõ: selector cần user interaction
     * không được UCSS nhận diện.
     *
     * JS: entry là ES module (`type="module"`); defer/delay/combine của LiteSpeed
     * dựng lại thẻ script và mất `type="module"` → app không chạy. Tắt luôn để cấu
     * hình plugin sau này không làm gãy luồng đặt phòng.
     */
    public static function bypassLiteSpeedOptimization(): void
    {
        if (self::$vueEntry === null) {
            return;
        }

        foreach (['optm-ucss', 'optm-css_comb', 'optm-css_async', 'optm-js_defer', 'optm-js_delay', 'optm-js_comb'] as $key) {
            do_action('litespeed_conf_force', $key, false);
        }
    }

    public static function enqueue(): void
    {
        if (is_admin() || get_query_var('vie_booking_quote') !== '') {
            return;
        }

        // Legacy vie-public.js — kept for [vie_hotel_search], [vie_checkout],
        // [vie_order_success] shortcodes outside the Vue app (e.g. /dat-phong page),
        // and frontend.css for single-hotel overrides.
        // Font: inherit from parent theme (no Google Fonts enqueue).
        $hasBookingAssets = is_singular('hotel') || self::hasBookingMount();
        if (!$hasBookingAssets) {
            return;
        }

        wp_enqueue_style(
            'vie-public',
            VIE_CHILD_URL . '/inc/assets/css/frontend.css',
            [],
            VIE_CHILD_VERSION
        );
        wp_enqueue_script(
            'vie-public',
            VIE_CHILD_URL . '/inc/assets/js/vie-public.js',
            [],
            VIE_CHILD_VERSION,
            true
        );
        wp_localize_script('vie-public', 'VieRest', [
            'root'        => esc_url_raw(rest_url(VIE_API_NAMESPACE . '/')),
            'nonce'       => wp_create_nonce('wp_rest'),
            'checkoutUrl' => esc_url_raw(home_url('/dat-phong/')),
            'successUrl'  => esc_url_raw(home_url('/dat-phong-thanh-cong/')),
        ]);

        // Vue 3 public-app — mount selectively per page type.
        $entry = null;
        if (is_singular('hotel') || self::pageHasMount('data-vie-public-hotel')) {
            $entry = 'src/entries/hotel.ts';
        } elseif (self::pageHasMount('data-vie-public-success')) {
            $entry = 'src/entries/success.ts';
        }

        if ($entry === null) {
            return;
        }
        self::$vueEntry = $entry;

        $manifest = self::loadManifest();
        if ($manifest === null) {
            return; // dist not built yet — fall back to legacy JS
        }

        $entryFile = $manifest[$entry] ?? null;
        if (!is_array($entryFile)) {
            return;
        }

        $base = VIE_CHILD_URL . '/public-app/dist/';
        $handleSuffix = sanitize_key(basename($entry, '.ts'));

        // Walk imports recursively to collect all CSS + shared JS chunks.
        $seen = [];
        $cssFiles = [];
        $jsFiles  = [];
        self::walkChunk($entry, $manifest, $seen, $cssFiles, $jsFiles);

        foreach (array_unique($cssFiles) as $css) {
            wp_enqueue_style(
                'vie-public-vue-css-' . md5($css),
                $base . $css,
                [],
                VIE_CHILD_VERSION
            );
        }
        foreach (array_unique($jsFiles) as $js) {
            wp_enqueue_script(
                'vie-public-vue-import-' . md5($js),
                $base . $js,
                [],
                VIE_CHILD_VERSION,
                true
            );
        }

        // Main entry chunk
        wp_enqueue_script(
            'vie-public-vue-' . $handleSuffix,
            $base . $entryFile['file'],
            [],
            VIE_CHILD_VERSION,
            true
        );
        wp_add_inline_script(
            'vie-public-vue-' . $handleSuffix,
            'window.VieRest=' . wp_json_encode([
                'root'       => esc_url_raw(rest_url(VIE_API_NAMESPACE . '/')),
                'nonce'      => wp_create_nonce('wp_rest'),
                'successUrl' => esc_url_raw(home_url('/dat-phong-thanh-cong/')),
            ]) . ';',
            'before'
        );

        // Add type=module to all our Vue scripts via filter
        add_filter('script_loader_tag', [self::class, 'asModule'], 10, 3);
    }

    public static function asModule(string $tag, string $handle, string $src): string
    {
        if (strpos($handle, 'vie-public-vue') !== 0) {
            return $tag;
        }
        // Only rewrite the external <script src=...> tag so inline before/after scripts are preserved.
        return (string) preg_replace_callback(
            '/<script\b[^>]*\bsrc=[^>]*>/i',
            static function (array $m): string {
                $openTag = $m[0];
                if (preg_match('/\btype\s*=/i', $openTag)) {
                    return (string) preg_replace('/\btype\s*=\s*(["\']).*?\1/i', 'type="module"', $openTag, 1);
                }
                return '<script type="module"' . substr($openTag, 7);
            },
            $tag,
            1
        );
    }

    /**
     * Private-link pages render only their manifest assets, without wp_head /
     * wp_footer hooks that may send the bearer URL to third-party analytics.
     *
     * @return array{entry:string,css:array<string>,imports:array<string>}|null
     */
    public static function standaloneEntry(string $entry): ?array
    {
        $manifest = self::loadManifest();
        $chunk = $manifest[$entry] ?? null;
        if (!is_array($chunk) || !is_string($chunk['file'] ?? null)) {
            return null;
        }

        $seen = $css = $imports = [];
        self::walkChunk($entry, $manifest, $seen, $css, $imports);
        $files = array_merge([$chunk['file']], $css, $imports);
        foreach ($files as $file) {
            // The build manifest is local, but do not emit unexpected paths.
            if (!is_string($file) || !preg_match('~^assets/[a-zA-Z0-9_./-]+$~D', $file)
                || str_contains($file, '..') || !is_file(VIE_CHILD_PATH . '/public-app/dist/' . $file)) {
                return null;
            }
        }

        self::$vueEntry = $entry;
        $base = VIE_CHILD_URL . '/public-app/dist/';
        return [
            'entry' => $base . $chunk['file'],
            'css' => array_values(array_map(static fn(string $file): string => $base . $file, array_unique($css))),
            'imports' => array_values(array_map(static fn(string $file): string => $base . $file, array_unique($imports))),
        ];
    }

    /**
     * Recursively gather CSS + shared JS imports for a Vite manifest entry.
     * @param array<string,array> $manifest
     * @param array<string,bool> $seen
     * @param string[] $cssFiles
     * @param string[] $jsFiles  (shared chunks; excludes the entry itself)
     */
    private static function walkChunk(string $key, array $manifest, array &$seen, array &$cssFiles, array &$jsFiles, bool $isEntry = true): void
    {
        if (isset($seen[$key])) return;
        $seen[$key] = true;
        $chunk = $manifest[$key] ?? null;
        if (!is_array($chunk)) return;

        foreach ((array) ($chunk['css'] ?? []) as $css) {
            $cssFiles[] = $css;
        }
        if (!$isEntry && !empty($chunk['file'])) {
            $jsFiles[] = (string) $chunk['file'];
        }
        foreach ((array) ($chunk['imports'] ?? []) as $imp) {
            self::walkChunk($imp, $manifest, $seen, $cssFiles, $jsFiles, false);
        }
    }

    private static function loadManifest(): ?array
    {
        // Vite outputs .vite/manifest.json by default in v5+
        $candidates = [
            VIE_CHILD_PATH . '/public-app/dist/.vite/manifest.json',
            VIE_CHILD_PATH . '/public-app/dist/manifest.json',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $json = file_get_contents($path);
                $data = json_decode($json, true);
                if (is_array($data)) return $data;
            }
        }
        return null;
    }

    private static function hasBookingMount(): bool
    {
        foreach ([
            'data-vie-public-hotel',
            'data-vie-public-success',
            'data-vie-hotel',
            'data-vie-checkout',
            'data-vie-success',
            'data-vie-search',
            'data-vie-rooms',
        ] as $attr) {
            if (self::pageHasMount($attr)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sniff the page content to see if a mount-point attribute is present.
     * Used to decide which Vue entry to load. We check `$post->post_content` first,
     * then short-circuit on hotel single template.
     */
    private static function pageHasMount(string $attr): bool
    {
        global $post;
        if (!$post instanceof \WP_Post) return false;
        $content = (string) $post->post_content;
        if (strpos($content, $attr) !== false) {
            return true;
        }
        // Shortcode tương ứng cũng tính là có mount: shortcode render ra phần tử mount
        // lúc hiển thị, nhưng quyết định enqueue chạy trước nên phải dò shortcode trong content.
        $shortcodeMap = [
            'data-vie-public-success' => 'vie_order_success',
            'data-vie-success'        => 'vie_order_success',
            'data-vie-search'         => 'vie_hotel_search',
            'data-vie-rooms'          => 'vie_hotel_rooms',
            'data-vie-checkout'       => 'vie_checkout',
        ];
        return isset($shortcodeMap[$attr]) && has_shortcode($content, $shortcodeMap[$attr]);
    }
}
