<?php
/**
 * Plugin Name: Slack Knowledge Collector
 * Description: Slack #knowledge-inbox チャネルの投稿を WordPress ナレッジとして自動保存
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/** OGP 取得用の共通設定 */
define('SKC_OGP_USER_AGENT', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');

/* ============================================================
 * 0. 動的 URL 切り替え（localhost / ngrok 両対応）
 *    外部アクセス時のリダイレクトループを防止
 * ============================================================ */
function skc_get_external_base(): string {
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    if (defined('WP_CLI') || php_sapi_name() === 'cli') {
        $base = '';
        return $base;
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '' || $host === 'localhost:8888') {
        $base = '';
        return $base;
    }
    $scheme = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']))
        ? $_SERVER['HTTP_X_FORWARDED_PROTO']
        : (is_ssl() ? 'https' : 'http');
    $base = $scheme . '://' . $host;
    return $base;
}

// WordPress の URL オプションを上書き
function skc_dynamic_site_url(string $url): string {
    $base = skc_get_external_base();
    if ($base === '') {
        return $url;
    }
    return str_replace(
        ['https://localhost:8888', 'http://localhost:8888'],
        $base,
        $url
    );
}
add_filter('option_siteurl', 'skc_dynamic_site_url');
add_filter('option_home', 'skc_dynamic_site_url');

// HTML 出力全体の localhost 参照を一括置換（テーマCSS・フォント等の漏れ防止）
add_action('template_redirect', 'skc_start_url_rewrite_buffer');
add_action('admin_init', 'skc_start_url_rewrite_buffer');
function skc_start_url_rewrite_buffer(): void {
    $base = skc_get_external_base();
    if ($base === '') {
        return;
    }
    ob_start(function (string $buffer) use ($base): string {
        return str_replace(
            ['https://localhost:8888', 'http://localhost:8888'],
            $base,
            $buffer
        );
    });
}

/* ============================================================
 * 2-1. カスタム投稿タイプ knowledge 登録
 * ============================================================ */
add_action('init', function () {
    register_post_type('knowledge', [
        'labels' => [
            'name'               => 'ナレッジ',
            'singular_name'      => 'ナレッジ',
            'add_new'            => '新規追加',
            'add_new_item'       => '新規ナレッジを追加',
            'edit_item'          => 'ナレッジを編集',
            'view_item'          => 'ナレッジを表示',
            'search_items'       => 'ナレッジを検索',
            'not_found'          => 'ナレッジが見つかりません',
            'not_found_in_trash' => 'ゴミ箱にナレッジはありません',
            'menu_name'          => 'ナレッジ',
        ],
        'public'       => true,
        'has_archive'  => true,
        'show_in_rest' => true,
        'menu_icon'    => 'dashicons-lightbulb',
        'supports'     => ['title', 'editor', 'custom-fields'],
        'rewrite'      => ['slug' => 'knowledge'],
    ]);

    /* ============================================================
     * 2-2. タクソノミー登録
     * ============================================================ */
    register_taxonomy('knowledge_genre', 'knowledge', [
        'labels' => [
            'name'          => 'ジャンル',
            'singular_name' => 'ジャンル',
            'add_new_item'  => '新規ジャンルを追加',
        ],
        'hierarchical' => true,
        'show_in_rest'  => true,
        'rewrite'       => ['slug' => 'knowledge-genre'],
    ]);

    register_taxonomy('knowledge_tag', 'knowledge', [
        'labels' => [
            'name'          => 'ナレッジタグ',
            'singular_name' => 'ナレッジタグ',
            'add_new_item'  => '新規タグを追加',
        ],
        'hierarchical' => false,
        'show_in_rest'  => true,
        'rewrite'       => ['slug' => 'knowledge-tag'],
    ]);

    /* デフォルトジャンル自動登録（未登録時のみ） */
    skc_seed_default_genres();
});

/**
 * デフォルトジャンルをシード（バージョン管理で差分適用）
 */
function skc_seed_default_genres(): void {
    $current_version = 2; // ジャンル定義を変えたらインクリメント
    if ((int) get_option('skc_genre_version', 0) >= $current_version) {
        return;
    }

    $defaults = [
        'AI'       => 'AI,人工知能,機械学習,LLM,GPT,Claude,深層学習,ニューラル,生成AI,ChatGPT,自然言語処理,NLP',
        '法務'     => '法務,契約,法律,コンプライアンス,規約,知的財産,特許,商標,利用規約,個人情報,GDPR,訴訟',
        '教育'     => '教育,研修,学習,トレーニング,eラーニング,セミナー,ワークショップ,オンボーディング,スキル,資格,カリキュラム',
        'インフラ' => 'インフラ,サーバー,AWS,Azure,GCP,Docker,Kubernetes,CI,CD,ネットワーク,クラウド,SRE,監視,デプロイ,Terraform',
        '雑談'     => '雑談,雑記,日記,つぶやき,メモ,ポエム,感想,ふりかえり,KPT,よもやま',
        'その他'   => '',
    ];

    // 定義にないジャンルを削除
    $existing = get_terms(['taxonomy' => 'knowledge_genre', 'hide_empty' => false]);
    if (!is_wp_error($existing)) {
        foreach ($existing as $term) {
            if (!array_key_exists($term->name, $defaults)) {
                wp_delete_term($term->term_id, 'knowledge_genre');
            }
        }
    }

    // 各ジャンルを追加 or 更新
    foreach ($defaults as $name => $keywords) {
        $term = get_term_by('name', $name, 'knowledge_genre');
        if ($term) {
            wp_update_term($term->term_id, 'knowledge_genre', [
                'description' => $keywords,
            ]);
        } else {
            $result = wp_insert_term($name, 'knowledge_genre');
            if (!is_wp_error($result)) {
                wp_update_term($result['term_id'], 'knowledge_genre', [
                    'description' => $keywords,
                ]);
            }
        }
    }

    update_option('skc_genre_version', $current_version);
}

/* ============================================================
 * 2-2b. 管理画面 ナレッジ一覧にカスタム列を追加
 * ============================================================ */
add_filter('manage_knowledge_posts_columns', function (array $columns): array {
    $new = [];
    foreach ($columns as $key => $label) {
        $new[$key] = $label;
        if ($key === 'title') {
            $new['knowledge_url']      = 'URL';
            $new['knowledge_genre']    = 'ジャンル';
            $new['knowledge_priority'] = '優先度';
            $new['knowledge_message']  = 'メッセージ';
        }
    }
    return $new;
});

add_action('manage_knowledge_posts_custom_column', function (string $column, int $post_id): void {
    switch ($column) {
        case 'knowledge_url':
            $url = get_post_meta($post_id, '_knowledge_url', true);
            if ($url !== '') {
                $display = esc_url($url);
                $short = mb_strlen($display) > 50 ? mb_substr($display, 0, 50) . '…' : $display;
                $ogp_title = get_post_meta($post_id, '_knowledge_url_title', true) ?: '';
                $ogp_desc  = get_post_meta($post_id, '_knowledge_url_description', true) ?: '';
                $ogp_image = get_post_meta($post_id, '_knowledge_url_image', true) ?: '';

                echo '<span class="skc-url-wrap">';
                echo '<a href="' . $display . '" target="_blank" rel="noopener noreferrer">' . esc_html($short) . '</a>';
                if ($ogp_title !== '') {
                    echo '<br><span class="skc-url-title">' . esc_html($ogp_title) . '</span>';
                }
                // ホバーカード用の隠しデータ（JS がbody直下のカードにコピーする）
                if ($ogp_title !== '' || $ogp_desc !== '' || $ogp_image !== '') {
                    echo '<span class="skc-ogp-data" style="display:none">';
                    if ($ogp_image !== '') {
                        echo '<img src="' . esc_url($ogp_image) . '" alt="" class="skc-ogp-card-img" loading="lazy">';
                    }
                    if ($ogp_title !== '') {
                        echo '<span class="skc-ogp-card-title">' . esc_html($ogp_title) . '</span>';
                    }
                    if ($ogp_desc !== '') {
                        $short_desc = mb_strlen($ogp_desc) > 120 ? mb_substr($ogp_desc, 0, 120) . '…' : $ogp_desc;
                        echo '<span class="skc-ogp-card-desc">' . esc_html($short_desc) . '</span>';
                    }
                    echo '<span class="skc-ogp-card-url">' . esc_html(parse_url($url, PHP_URL_HOST)) . '</span>';
                    echo '</span>';
                }
                echo '</span>';
            } else {
                echo '—';
            }
            break;
        case 'knowledge_genre':
            $terms = get_the_terms($post_id, 'knowledge_genre');
            if (!empty($terms) && !is_wp_error($terms)) {
                $chips = [];
                foreach ($terms as $term) {
                    $chips[] = '<span class="skc-chip skc-chip-genre">' . esc_html($term->name) . '</span>';
                }
                echo implode(' ', $chips);
            } else {
                echo '—';
            }
            break;
        case 'knowledge_priority':
            $p = get_post_meta($post_id, '_knowledge_priority', true) ?: 'Z';
            $class = 'skc-chip skc-chip-priority-' . strtolower($p);
            echo '<span class="skc-editable skc-editable-priority ' . esc_attr($class) . '" data-post-id="' . $post_id . '" data-field="priority" data-value="' . esc_attr($p) . '">' . esc_html($p) . '</span>';
            break;
        case 'knowledge_message':
            $msg = get_post_meta($post_id, '_knowledge_message', true) ?: '';
            $display = $msg !== '' ? $msg : '—';
            echo '<span class="skc-editable skc-editable-message" data-post-id="' . $post_id . '" data-field="message" data-value="' . esc_attr($msg) . '">' . esc_html($display) . '</span>';
            break;
    }
}, 10, 2);

/* ============================================================
 * 2-2c. 管理画面カスタム列の CSS
 * ============================================================ */
add_action('admin_head', function () {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'edit-knowledge') {
        return;
    }
    ?>
    <style>
    .skc-chip {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 12px;
        font-size: 12px;
        line-height: 1.6;
        font-weight: 500;
        white-space: nowrap;
    }
    .skc-chip-genre {
        background: #e3f2fd;
        color: #1565c0;
        border: 1px solid #90caf9;
    }
    .skc-col-message {
        font-size: 13px;
        color: #333;
    }
    .skc-chip-priority-c { background: #e8eaf6; color: #283593; border: 1px solid #9fa8da; }
    .skc-chip-priority-a { background: #fff3e0; color: #e65100; border: 1px solid #ffcc80; }
    .skc-chip-priority-b { background: #e8f5e9; color: #2e7d32; border: 1px solid #a5d6a7; }
    .skc-chip-priority-- { background: #f5f5f5; color: #757575; border: 1px solid #e0e0e0; }
    .skc-url-title {
        color: #666;
        font-size: 12px;
        line-height: 1.4;
    }
    /* OGP ホバーカード — body 直下に JS で配置 */
    .skc-ogp-card {
        display: none;
        position: fixed;
        z-index: 100000;
        width: 320px;
        background: #fff;
        border: 1px solid #ddd;
        border-radius: 8px;
        box-shadow: 0 8px 24px rgba(0,0,0,.18);
        overflow: hidden;
        pointer-events: none;
    }
    .skc-ogp-card.is-visible {
        display: flex;
        flex-direction: column;
    }
    .skc-ogp-card-img {
        width: 100%;
        height: 160px;
        object-fit: cover;
        display: block;
    }
    .skc-ogp-card-title {
        display: block;
        padding: 10px 12px 2px;
        font-size: 13px;
        font-weight: 600;
        color: #1d1d1f;
        line-height: 1.4;
    }
    .skc-ogp-card-desc {
        display: block;
        padding: 4px 12px 8px;
        font-size: 12px;
        color: #666;
        line-height: 1.5;
    }
    .skc-ogp-card-url {
        display: block;
        padding: 6px 12px 10px;
        font-size: 11px;
        color: #999;
        border-top: 1px solid #f0f0f0;
    }
    .column-knowledge_url { width: 30%; }
    .column-knowledge_genre { width: 15%; }
    .skc-chip-priority-z { background: #f5f5f5; color: #757575; border: 1px solid #e0e0e0; }
    .column-knowledge_priority { width: 6%; text-align: center; }
    .column-knowledge_message { width: 15%; }

    /* インライン編集 */
    .skc-editable { cursor: pointer; }
    .skc-editable:hover { opacity: .7; }
    .skc-editable-message { display: inline-block; min-width: 40px; min-height: 1.2em; }
    .skc-inline-select {
        font-size: 13px; padding: 2px 4px; border-radius: 4px;
        border: 1px solid #0073aa; outline: none;
    }
    .skc-inline-input {
        font-size: 13px; padding: 2px 6px; border-radius: 4px;
        border: 1px solid #0073aa; outline: none; width: 100%; box-sizing: border-box;
    }
    .skc-saving { opacity: .5; pointer-events: none; }
    </style>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        /* ---- OGP ホバーカード ---- */
        var card = document.createElement('div');
        card.className = 'skc-ogp-card';
        document.body.appendChild(card);

        document.addEventListener('mouseenter', function(e) {
            var wrap = e.target.closest('.skc-url-wrap');
            if (!wrap) return;
            var data = wrap.querySelector('.skc-ogp-data');
            if (!data) return;
            card.innerHTML = data.innerHTML;
            card.classList.add('is-visible');
            positionCard(e);
        }, true);

        document.addEventListener('mousemove', function(e) {
            if (!card.classList.contains('is-visible')) return;
            positionCard(e);
        }, true);

        document.addEventListener('mouseleave', function(e) {
            var wrap = e.target.closest('.skc-url-wrap');
            if (!wrap) return;
            card.classList.remove('is-visible');
            card.innerHTML = '';
        }, true);

        function positionCard(e) {
            var x = e.clientX + 12;
            var y = e.clientY + 12;
            if (x + 330 > window.innerWidth) x = e.clientX - 332;
            if (y + card.offsetHeight > window.innerHeight) y = e.clientY - card.offsetHeight - 12;
            card.style.left = x + 'px';
            card.style.top = y + 'px';
        }

        /* ---- インライン編集 ---- */
        var ajaxUrl = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
        var nonce   = '<?php echo wp_create_nonce('skc_inline_edit'); ?>';

        document.addEventListener('click', function(e) {
            var el = e.target.closest('.skc-editable');
            if (!el || el.querySelector('select, input')) return;

            var field  = el.dataset.field;
            var postId = el.dataset.postId;
            var value  = el.dataset.value;

            if (field === 'priority') {
                var sel = document.createElement('select');
                sel.className = 'skc-inline-select';
                ['A','B','C','Z'].forEach(function(v) {
                    var opt = document.createElement('option');
                    opt.value = v; opt.textContent = v;
                    if (v === value) opt.selected = true;
                    sel.appendChild(opt);
                });
                el.textContent = '';
                el.appendChild(sel);
                sel.focus();
                sel.addEventListener('change', function() { save(el, postId, field, sel.value); });
                sel.addEventListener('blur', function() { save(el, postId, field, sel.value); });
            } else if (field === 'message') {
                var inp = document.createElement('input');
                inp.type = 'text';
                inp.className = 'skc-inline-input';
                inp.value = value;
                el.textContent = '';
                el.appendChild(inp);
                inp.focus();
                inp.addEventListener('keydown', function(ev) {
                    if (ev.key === 'Enter') { ev.preventDefault(); save(el, postId, field, inp.value); }
                    if (ev.key === 'Escape') { restore(el); }
                });
                inp.addEventListener('blur', function() { save(el, postId, field, inp.value); });
            }
        });

        function save(el, postId, field, newValue) {
            el.classList.add('skc-saving');
            var fd = new FormData();
            fd.append('action', 'skc_inline_edit');
            fd.append('_ajax_nonce', nonce);
            fd.append('post_id', postId);
            fd.append('field', field);
            fd.append('value', newValue);
            fetch(ajaxUrl, { method: 'POST', body: fd })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    el.classList.remove('skc-saving');
                    if (res.success) {
                        el.dataset.value = newValue;
                        if (field === 'priority') {
                            el.className = 'skc-editable skc-editable-priority skc-chip skc-chip-priority-' + newValue.toLowerCase();
                            el.textContent = newValue;
                        } else {
                            el.textContent = newValue || '\u2014';
                        }
                    } else {
                        restore(el);
                    }
                })
                .catch(function() { el.classList.remove('skc-saving'); restore(el); });
        }

        function restore(el) {
            var v = el.dataset.value;
            if (el.dataset.field === 'message') {
                el.textContent = v || '\u2014';
            } else {
                el.textContent = v;
            }
        }

        /* ---- クイック編集プリフィル ---- */
        var origEdit = inlineEditPost.edit;
        inlineEditPost.edit = function(id) {
            origEdit.apply(this, arguments);
            // id はリンク要素 or 文字列
            if (typeof id === 'object') {
                id = this.getId(id);
            }
            var row = document.getElementById('post-' + id);
            if (!row) return;
            var editRow = document.getElementById('edit-' + id);
            if (!editRow) return;

            var pEl = row.querySelector('.skc-editable-priority');
            if (pEl) {
                var sel = editRow.querySelector('select[name="skc_priority"]');
                if (sel) sel.value = pEl.dataset.value || 'Z';
            }
            var mEl = row.querySelector('.skc-editable-message');
            if (mEl) {
                var inp = editRow.querySelector('input[name="skc_message"]');
                if (inp) inp.value = mEl.dataset.value || '';
            }
        };
    });
    </script>
    <?php
});

/* ============================================================
 * 2-2d. 既存ナレッジの OGP 一括取得
 * ============================================================ */
add_action('admin_init', function () {
    if (!isset($_GET['skc_fetch_ogp']) || $_GET['skc_fetch_ogp'] !== '1') {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }
    check_admin_referer('skc_fetch_ogp_nonce');

    $posts = get_posts([
        'post_type'      => 'knowledge',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => [
            'relation' => 'AND',
            ['key' => '_knowledge_url', 'value' => '', 'compare' => '!='],
            [
                'relation' => 'OR',
                ['key' => '_knowledge_url_title', 'compare' => 'NOT EXISTS'],
                ['key' => '_knowledge_url_title', 'value' => ''],
            ],
        ],
    ]);

    $count = 0;
    foreach ($posts as $post_id) {
        $url = get_post_meta($post_id, '_knowledge_url', true);
        if ($url === '') {
            continue;
        }
        if (skc_is_twitter_url($url)) {
            $ogp = skc_fetch_twitter_ogp($url);
        } else {
            $response = wp_remote_get($url, [
                'timeout'    => 10,
                'user-agent' => SKC_OGP_USER_AGENT,
                'sslverify'  => false,
            ]);
            if (is_wp_error($response)) {
                continue;
            }
            $body = wp_remote_retrieve_body($response);
            if ($body === '') {
                continue;
            }
            $ogp = skc_extract_ogp($body);
        }
        if ($ogp['title'] !== '') {
            update_post_meta($post_id, '_knowledge_url_title', sanitize_text_field($ogp['title']));
        }
        if ($ogp['description'] !== '') {
            update_post_meta($post_id, '_knowledge_url_description', sanitize_text_field($ogp['description']));
        }
        if ($ogp['image'] !== '') {
            update_post_meta($post_id, '_knowledge_url_image', esc_url_raw($ogp['image']));
        }
        $count++;
    }

    set_transient('skc_ogp_fetched_count', $count, 30);
    wp_safe_redirect(admin_url('edit.php?post_type=knowledge&skc_ogp_done=1'));
    exit;
});

add_action('admin_notices', function () {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'edit-knowledge') {
        return;
    }

    // 完了メッセージ
    if (isset($_GET['skc_ogp_done'])) {
        $count = get_transient('skc_ogp_fetched_count') ?: 0;
        delete_transient('skc_ogp_fetched_count');
        echo '<div class="notice notice-success is-dismissible"><p>';
        echo esc_html("{$count} 件のナレッジから OGP 情報を取得しました。");
        echo '</p></div>';
        return;
    }

    // 未取得の件数を確認
    $missing = get_posts([
        'post_type'      => 'knowledge',
        'posts_per_page' => 1,
        'fields'         => 'ids',
        'meta_query'     => [
            'relation' => 'AND',
            ['key' => '_knowledge_url', 'value' => '', 'compare' => '!='],
            [
                'relation' => 'OR',
                ['key' => '_knowledge_url_title', 'compare' => 'NOT EXISTS'],
                ['key' => '_knowledge_url_title', 'value' => ''],
            ],
        ],
    ]);

    if (!empty($missing)) {
        $url = wp_nonce_url(
            admin_url('edit.php?post_type=knowledge&skc_fetch_ogp=1'),
            'skc_fetch_ogp_nonce'
        );
        echo '<div class="notice notice-info"><p>';
        echo 'OGP 情報が未取得のナレッジがあります。 ';
        echo '<a href="' . esc_url($url) . '" class="button button-small">OGP を一括取得</a>';
        echo '</p></div>';
    }
});

/* ============================================================
 * 2-3. REST API エンドポイント
 * ============================================================ */
add_action('rest_api_init', function () {
    register_rest_route('kb/v1', '/slack/events', [
        'methods'             => 'POST',
        'callback'            => 'skc_handle_slack_event',
        'permission_callback' => '__return_true',
    ]);
});

/* ============================================================
 * 2-4. 互換エンドポイント /slack/events
 * ============================================================ */
add_action('parse_request', function () {
    $request_uri = $_SERVER['REQUEST_URI'] ?? '';
    $path = parse_url($request_uri, PHP_URL_PATH);

    if (rtrim($path, '/') === '/slack/events' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $result = skc_handle_slack_event_raw();
        wp_send_json($result['body'], $result['status']);
        exit;
    }
});

/* ============================================================
 * メイン処理関数
 * ============================================================ */

/**
 * REST API コールバック（WP_REST_Request 経由）
 */
function skc_handle_slack_event(WP_REST_Request $request): WP_REST_Response {
    $result = skc_process_slack_request();
    return new WP_REST_Response($result['body'], $result['status']);
}

/**
 * 互換エンドポイント用（raw）
 */
function skc_handle_slack_event_raw(): array {
    return skc_process_slack_request();
}

/**
 * 共通処理
 */
function skc_process_slack_request(): array {
    $raw_body = file_get_contents('php://input');
    $payload  = json_decode($raw_body, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
        skc_log('Invalid JSON payload');
        return ['status' => 400, 'body' => ['error' => 'Invalid JSON']];
    }

    /* ------ 2-6. URL Verification ------ */
    if (($payload['type'] ?? '') === 'url_verification') {
        skc_log('URL verification received');
        return ['status' => 200, 'body' => ['challenge' => $payload['challenge'] ?? '']];
    }

    /* ------ 2-5. Slack 署名検証 ------ */
    $signing_secret = defined('SLACK_SIGNING_SECRET')
        ? SLACK_SIGNING_SECRET
        : (getenv('SLACK_SIGNING_SECRET') ?: '');

    if ($signing_secret !== '' && !skc_verify_slack_signature($raw_body, $signing_secret)) {
        return ['status' => 401, 'body' => ['error' => 'Invalid signature']];
    }

    /* ------ イベント処理 ------ */
    if (($payload['type'] ?? '') !== 'event_callback') {
        return ['status' => 200, 'body' => ['ok' => true]];
    }

    $event = $payload['event'] ?? [];
    $event_id = $payload['event_id'] ?? '';

    // デバッグ: WP_DEBUG 有効時のみイベント内容をログ出力
    if (defined('WP_DEBUG') && WP_DEBUG) {
        skc_log('Event received: ' . wp_json_encode($event, JSON_UNESCAPED_UNICODE));
    }

    /* ------ Catch-up 実行中ガード ------ */
    // Catch-up 処理中は Webhook を一時待機させる（レースコンディション防止）
    if (get_transient('skc_catchup_running')) {
        skc_log("Webhook deferred: catch-up running, ts={$event['ts']}");
        // 200 を返すと Slack はリトライしないので、catch-up に任せる
        return ['status' => 200, 'body' => ['ok' => true, 'skipped' => 'catchup_running']];
    }

    /* ------ 2-10. 重複排除 ------ */
    if ($event_id !== '' && skc_event_already_processed($event_id)) {
        skc_log("Duplicate event skipped: {$event_id}");
        return ['status' => 200, 'body' => ['ok' => true, 'skipped' => 'duplicate']];
    }

    // ts ベース重複排除（Catch-up で既に保存済みのメッセージをスキップ）
    $msg_ts = $event['ts'] ?? '';
    if ($msg_ts !== '' && skc_ts_already_processed($msg_ts)) {
        skc_log("Duplicate ts skipped (already caught up): {$msg_ts}");
        return ['status' => 200, 'body' => ['ok' => true, 'skipped' => 'duplicate_ts']];
    }

    /* ------ 2-7. メッセージフィルタ ------ */
    if (!skc_is_target_message($event)) {
        return ['status' => 200, 'body' => ['ok' => true, 'skipped' => 'not_target']];
    }

    /* ------ パース & バリデーション & 保存 ------ */
    $parsed = skc_parse_message($event['text']);

    $validation = skc_validate($parsed);
    if ($validation !== true) {
        skc_log("Validation failed: {$validation}");
        $channel = $event['channel'] ?? '';
        $ts      = $event['ts'] ?? '';
        if ($channel !== '') {
            skc_slack_post_message($channel, '登録されませんでした。', [], $ts);
        }
        return ['status' => 200, 'body' => ['ok' => true, 'skipped' => $validation]];
    }

    /* ------ 重複URL チェック ------ */
    if ($parsed['url'] !== '') {
        $existing_id = skc_find_existing_by_url($parsed['url']);
        if ($existing_id !== null) {
            $channel  = $event['channel'] ?? '';
            $msg_ts   = $event['ts'] ?? '';

            if ($channel !== '') {
                $existing_message  = get_post_meta($existing_id, '_knowledge_message', true) ?: '';
                $existing_priority = get_post_meta($existing_id, '_knowledge_priority', true) ?: 'Z';

                // Slack button value は最大2000文字のため、必要最小限のデータのみ格納
                $payload_json = wp_json_encode([
                    'parsed'      => [
                        'url'             => $parsed['url'],
                        'priority'        => $parsed['priority'],
                        'message'         => $parsed['message'],
                        '_priority_count' => $parsed['_priority_count'],
                        '_message_count'  => $parsed['_message_count'],
                    ],
                    'event_id'    => $event_id,
                    'existing_id' => $existing_id,
                ]);

                $has_new_message  = ($parsed['_message_count'] ?? 0) > 0;
                $has_new_priority = ($parsed['_priority_count'] ?? 0) > 0;

                $new_message_display  = $has_new_message  ? $parsed['message']  : '（変更なし）';
                $new_priority_display = $has_new_priority ? $parsed['priority'] : '（変更なし）';

                $comparison  = "この URL は既に登録済みです。上書きしますか？\n\n";
                $comparison .= "〇 上書き前\n";
                $comparison .= "　メッセージ：{$existing_message}\n";
                $comparison .= "　優先度：{$existing_priority}\n\n";
                $comparison .= "〇 上書き後\n";
                $comparison .= "　メッセージ：{$new_message_display}\n";
                $comparison .= "　優先度：{$new_priority_display}";

                $blocks = [
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => $comparison,
                        ],
                    ],
                    [
                        'type' => 'actions',
                        'elements' => [
                            [
                                'type'      => 'button',
                                'text'      => ['type' => 'plain_text', 'text' => '上書きする'],
                                'style'     => 'primary',
                                'action_id' => 'skc_duplicate_save',
                                'value'     => $payload_json,
                            ],
                            [
                                'type'      => 'button',
                                'text'      => ['type' => 'plain_text', 'text' => 'キャンセル'],
                                'action_id' => 'skc_duplicate_cancel',
                                'value'     => 'cancel',
                            ],
                        ],
                    ],
                ];

                $fallback_text = "この URL は既に登録済みです。上書きしますか？";
                skc_slack_post_message($channel, $fallback_text, $blocks, $msg_ts);
            }

            skc_log("Duplicate URL detected: {$parsed['url']} (existing post_id={$existing_id})");
            return ['status' => 200, 'body' => ['ok' => true, 'skipped' => 'duplicate_url', 'existing_post_id' => $existing_id]];
        }
    }

    /* ------ URL 同期フェッチ & 自動補完 ------ */
    $ogp = ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];

    if ($parsed['url'] !== '') {
        if (skc_is_twitter_url($parsed['url'])) {
            $ogp = skc_fetch_twitter_ogp($parsed['url']);
        } else {
            $response = wp_remote_get($parsed['url'], [
                'timeout'    => 10,
                'user-agent' => SKC_OGP_USER_AGENT,
                'sslverify'  => false,
            ]);

            if (!is_wp_error($response)) {
                $body = wp_remote_retrieve_body($response);
                if ($body !== '') {
                    $ogp = skc_extract_ogp($body);
                }
            } else {
                skc_log('URL fetch failed: ' . $response->get_error_message());
            }
        }

        // タイトル（kb）は常に OGP から自動取得
        if ($parsed['kb'] === '' && $ogp['title'] !== '') {
            $parsed['kb'] = $ogp['title'];
        }
        // OGP タイトルも空なら URL をタイトル代わりに
        if ($parsed['kb'] === '') {
            $parsed['kb'] = $parsed['url'];
        }

        // ジャンル自動判定（キーワードマッチング）
        if (empty($parsed['genre'])) {
            $match_text = $ogp['title'] . ' ' . $ogp['description'] . ' ' . $ogp['body_text'];
            $detected = skc_auto_detect_genre($match_text);
            if (!empty($detected)) {
                $parsed['genre'] = $detected;
            }
        }
    }

    $post_id = skc_save_knowledge($parsed, $event, $event_id, $ogp);

    if (is_wp_error($post_id)) {
        skc_log('Save failed: ' . $post_id->get_error_message());
        return ['status' => 500, 'body' => ['error' => 'Save failed']];
    }

    // Catch-up 用: 最後に処理した ts を記録
    $ts = $event['ts'] ?? '';
    if ($ts !== '') {
        $current_ts = get_option('skc_last_catchup_ts', '0');
        if ((float) $ts > (float) $current_ts) {
            update_option('skc_last_catchup_ts', $ts, false);
        }
    }

    // 成功リアクション ✅
    $channel = $event['channel'] ?? '';
    $ts      = $event['ts'] ?? '';
    if ($channel !== '' && $ts !== '') {
        skc_slack_add_reaction($channel, $ts);
    }

    skc_log("Knowledge saved: post_id={$post_id}, title={$parsed['kb']}");
    return ['status' => 200, 'body' => ['ok' => true, 'post_id' => $post_id]];
}

/* ============================================================
 * 2-5. Slack 署名検証
 * ============================================================ */
function skc_verify_slack_signature(string $raw_body, string $signing_secret): bool {
    $timestamp = $_SERVER['HTTP_X_SLACK_REQUEST_TIMESTAMP'] ?? '';
    $signature = $_SERVER['HTTP_X_SLACK_SIGNATURE'] ?? '';

    if ($timestamp === '' || $signature === '') {
        skc_log('Missing Slack signature headers');
        return false;
    }

    // タイムスタンプ ±5分チェック
    if (abs(time() - (int) $timestamp) > 300) {
        skc_log('Slack request timestamp too old');
        return false;
    }

    $sig_basestring = "v0:{$timestamp}:{$raw_body}";
    $computed = 'v0=' . hash_hmac('sha256', $sig_basestring, $signing_secret);

    if (!hash_equals($computed, $signature)) {
        skc_log('Slack signature mismatch');
        return false;
    }

    return true;
}

/* ============================================================
 * 2-7. メッセージフィルタ
 * ============================================================ */
function skc_is_target_message(array $event): bool {
    if (($event['type'] ?? '') !== 'message') {
        return false;
    }
    if (isset($event['subtype'])) {
        return false;
    }
    // Bot 自身の投稿を除外（無限ループ防止）
    if (isset($event['bot_id']) || isset($event['bot_profile'])) {
        return false;
    }

    $target_channel = defined('SLACK_TARGET_CHANNEL_ID')
        ? SLACK_TARGET_CHANNEL_ID
        : (getenv('SLACK_TARGET_CHANNEL_ID') ?: '');

    if ($target_channel !== '' && ($event['channel'] ?? '') !== $target_channel) {
        return false;
    }

    // 対象チャンネルへの通常メッセージすべてを処理対象にする
    $text = trim($event['text'] ?? '');
    return $text !== '';
}

/* ============================================================
 * 2-7. メッセージパーサー
 * ============================================================ */
function skc_parse_message(string $text): array {
    $result = [
        'kb'       => '',
        'url'      => '',
        'genre'    => [],
        'tags'     => [],
        'priority' => 'Z',
        'message'  => '',
    ];

    $lines = preg_split('/\r?\n/', $text);

    $urls       = [];
    $priorities = [];
    $messages   = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }

        // URL判定: http で始まる行（Slack の <http...> 形式含む）
        if (preg_match('/^(?:<)?https?:\/\//i', $trimmed)) {
            if (preg_match('/^<([^|>]+)/', $trimmed, $um)) {
                $urls[] = $um[1];
            } else {
                $urls[] = $trimmed;
            }
            continue;
        }

        // 優先度判定: A / B / C / Z のいずれか1文字のみ（大小文字無視）
        if (preg_match('/^[abcz]$/i', $trimmed)) {
            $priorities[] = strtoupper($trimmed);
            continue;
        }

        // 上記以外の空でない行 → メッセージ
        $messages[] = $trimmed;
    }

    if (count($urls) === 1) {
        $result['url'] = skc_normalize_url($urls[0]);
    }
    if (count($priorities) === 1) {
        $result['priority'] = $priorities[0];
    }
    if (count($messages) === 1) {
        $result['message'] = $messages[0];
    }

    // バリデーション用カウント
    $result['_url_count']      = count($urls);
    $result['_priority_count'] = count($priorities);
    $result['_message_count']  = count($messages);

    return $result;
}

/* ============================================================
 * 2-8. バリデーション
 * ============================================================ */
function skc_validate(array $parsed) {
    // URL が正確に1個あること（必須）
    $url_count = $parsed['_url_count'] ?? 0;
    if ($url_count !== 1) {
        return 'invalid_format';
    }

    // URL が有効形式であること
    if (!filter_var($parsed['url'], FILTER_VALIDATE_URL)) {
        return 'url_invalid';
    }

    // 優先度は 0個 or 1個
    $priority_count = $parsed['_priority_count'] ?? 0;
    if ($priority_count > 1) {
        return 'invalid_format';
    }

    // メッセージは 0個 or 1個
    $message_count = $parsed['_message_count'] ?? 0;
    if ($message_count > 1) {
        return 'invalid_format';
    }

    return true;
}

/* ============================================================
 * 2-9. 保存処理
 * ============================================================ */
function skc_save_knowledge(array $parsed, array $event, string $event_id, array $ogp = []): int|WP_Error {
    // ts ベースの排他ロック（レースコンディション防止）
    $ts = $event['ts'] ?? '';
    if ($ts !== '') {
        $lock_key = 'skc_lock_' . md5($ts);
        // set_transient は内部で wp_options に INSERT するため、同時実行時に片方だけ成功する
        // ただし MySQL の autocommit では完全な排他にならないので、保存直前にも再チェック
        if (get_transient($lock_key)) {
            skc_log("Lock exists, skipping duplicate save for ts={$ts}");
            return new WP_Error('duplicate_locked', 'Already being processed');
        }
        set_transient($lock_key, 1, 300); // 5分間ロック

        // ロック取得後に再度 ts 重複チェック（別プロセスが先に保存完了している可能性）
        if (skc_ts_already_processed($ts)) {
            skc_log("Post already exists after lock for ts={$ts}");
            return new WP_Error('duplicate_ts', 'Already saved by another process');
        }
    }

    $post_data = [
        'post_type'    => 'knowledge',
        'post_title'   => sanitize_text_field($parsed['kb']),
        'post_content' => '',
        'post_status'  => 'publish',
    ];

    $post_id = wp_insert_post($post_data, true);

    if (is_wp_error($post_id)) {
        return $post_id;
    }

    // タクソノミー設定
    if (!empty($parsed['genre'])) {
        wp_set_object_terms($post_id, $parsed['genre'], 'knowledge_genre');
    }
    if (!empty($parsed['tags'])) {
        wp_set_object_terms($post_id, $parsed['tags'], 'knowledge_tag');
    }

    // カスタムフィールド
    update_post_meta($post_id, '_knowledge_url', esc_url_raw($parsed['url']));
    update_post_meta($post_id, '_knowledge_priority', sanitize_text_field($parsed['priority']));
    update_post_meta($post_id, '_knowledge_message', sanitize_text_field($parsed['message'] ?? ''));
    update_post_meta($post_id, '_slack_event_id', sanitize_text_field($event_id));
    update_post_meta($post_id, '_slack_user', sanitize_text_field($event['user'] ?? ''));
    update_post_meta($post_id, '_slack_ts', sanitize_text_field($event['ts'] ?? ''));

    // OGP メタ情報を同期的に保存
    if (!empty($ogp['title'])) {
        update_post_meta($post_id, '_knowledge_url_title', sanitize_text_field($ogp['title']));
    }
    if (!empty($ogp['description'])) {
        update_post_meta($post_id, '_knowledge_url_description', sanitize_text_field($ogp['description']));
    }
    if (!empty($ogp['image'])) {
        update_post_meta($post_id, '_knowledge_url_image', esc_url_raw($ogp['image']));
    }

    return $post_id;
}

/* ============================================================
 * 2-10. 重複排除
 * ============================================================ */
function skc_event_already_processed(string $event_id): bool {
    $query = new WP_Query([
        'post_type'  => 'knowledge',
        'meta_key'   => '_slack_event_id',
        'meta_value' => $event_id,
        'posts_per_page' => 1,
        'fields'     => 'ids',
    ]);

    return $query->have_posts();
}

/**
 * x.com / twitter.com の URL かどうか判定
 */
function skc_is_twitter_url(string $url): bool {
    return (bool) preg_match('#^https?://(?:x\.com|twitter\.com)/#i', $url);
}

/**
 * x.com / twitter.com の URL を fxtwitter.com 経由で OGP 取得
 * fxtwitter は Bot UA でないとリダイレクトするため専用 UA を使用
 */
function skc_fetch_twitter_ogp(string $url): array {
    $fx_url = preg_replace('#^(https?://)(?:x\.com|twitter\.com)/#i', '$1fxtwitter.com/', $url);
    $response = wp_remote_get($fx_url, [
        'timeout'    => 10,
        'user-agent' => 'bot',
        'sslverify'  => false,
    ]);
    if (is_wp_error($response)) {
        return ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];
    }
    $body = wp_remote_retrieve_body($response);
    if ($body === '') {
        return ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];
    }
    return skc_extract_ogp($body);
}

/**
 * HTML から OGP メタ情報を抽出
 */
function skc_extract_ogp(string $html): array {
    $result = ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];

    // property="og:xxx" content="..." の両方向に対応
    $og_patterns = [
        'title'       => 'og:title',
        'description' => 'og:description',
        'image'       => 'og:image',
    ];

    foreach ($og_patterns as $key => $property) {
        $prop_re = preg_quote($property, '/');
        // property が先（バックリファレンスで引用符を正しくペアリング）
        if (preg_match('/<meta[^>]+property=(["\'])' . $prop_re . '\1[^>]+content=(["\'])(.+?)\2/i', $html, $m)) {
            $result[$key] = $m[3];
        // content が先
        } elseif (preg_match('/<meta[^>]+content=(["\'])(.+?)\1[^>]+property=(["\'])' . $prop_re . '\3/i', $html, $m)) {
            $result[$key] = $m[2];
        }
    }

    // フォールバック: <title> タグ
    if ($result['title'] === '' && preg_match('/<title[^>]*>([^<]+)<\/title>/i', $html, $m)) {
        $result['title'] = $m[1];
    }

    // フォールバック: meta description
    if ($result['description'] === '') {
        if (preg_match('/<meta[^>]+name=(["\'])description\1[^>]+content=(["\'])(.+?)\2/i', $html, $m)) {
            $result['description'] = $m[3];
        } elseif (preg_match('/<meta[^>]+content=(["\'])(.+?)\1[^>]+name=(["\'])description\3/i', $html, $m)) {
            $result['description'] = $m[2];
        }
    }

    // ページ本文テキスト抽出（ジャンル自動判定用）
    $body_html = $html;
    if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $bm)) {
        $body_html = $bm[1];
    }
    // script, style, nav, header, footer を除去
    $body_html = preg_replace('/<(script|style|nav|header|footer)[^>]*>.*?<\/\1>/is', '', $body_html);
    // HTMLタグ除去 → 連続空白を圧縮
    $body_text = strip_tags($body_html);
    $body_text = preg_replace('/\s+/u', ' ', $body_text);
    $result['body_text'] = trim(mb_substr($body_text, 0, 5000));

    // HTML エンティティをデコード
    foreach ($result as $key => $val) {
        $result[$key] = trim(html_entity_decode($val, ENT_QUOTES, 'UTF-8'));
    }

    return $result;
}

/* ============================================================
 * 2-10c. ジャンル自動判定（キーワードマッチング）
 *   knowledge_genre タクソノミー各タームの「説明」欄にカンマ区切りキーワードを登録
 *   例: AI ジャンル → "AI,人工知能,機械学習,LLM,GPT,Claude,深層学習"
 * ============================================================ */
function skc_auto_detect_genre(string $text): array {
    if ($text === '') {
        return [];
    }

    $terms = get_terms([
        'taxonomy'   => 'knowledge_genre',
        'hide_empty' => false,
    ]);

    if (is_wp_error($terms) || empty($terms)) {
        return [];
    }

    $scores = [];
    foreach ($terms as $term) {
        // 説明欄からキーワードリストを取得
        $keywords_raw = $term->description ?? '';
        if ($keywords_raw === '') {
            continue;
        }
        $keywords = array_filter(array_map('trim', preg_split('/[,\x{3001}]/u', $keywords_raw)));
        if (empty($keywords)) {
            continue;
        }

        $count = 0;
        foreach ($keywords as $kw) {
            // 大小文字無視でマッチング（日本語対応）
            $count += mb_substr_count(mb_strtolower($text), mb_strtolower($kw));
        }

        if ($count > 0) {
            $scores[$term->name] = $count;
        }
    }

    if (empty($scores)) {
        return [];
    }

    // ヒット数降順でソートし上位3つを返す
    arsort($scores);
    return array_slice(array_keys($scores), 0, 3);
}

/* ============================================================
 * 2-11b. URL 正規化（重複検知精度向上）
 *   末尾スラッシュ除去、トラッキングパラメータ除去
 * ============================================================ */
function skc_normalize_url(string $url): string {
    if ($url === '') {
        return '';
    }

    // パース
    $parts = parse_url($url);
    if ($parts === false || empty($parts['host'])) {
        return $url;
    }

    // スキーム正規化
    $scheme = strtolower($parts['scheme'] ?? 'https');

    // ホスト正規化: 小文字化のみ（www. は維持 — 除去するとアクセスできないサイトがある）
    $host = strtolower($parts['host']);

    // パス: 末尾スラッシュ除去（ルート "/" は除く）
    $path = $parts['path'] ?? '/';
    if ($path !== '/' && str_ends_with($path, '/')) {
        $path = rtrim($path, '/');
    }

    // クエリ: トラッキングパラメータ除去
    $query = '';
    if (!empty($parts['query'])) {
        parse_str($parts['query'], $params);
        $tracking = [
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
            'fbclid', 'gclid', 'gad_source', 'gbraid', 'wbraid',
            'mc_cid', 'mc_eid', 'ref', 'ref_src', 'ref_url',
        ];
        foreach ($tracking as $key) {
            unset($params[$key]);
        }
        if (!empty($params)) {
            ksort($params);
            $query = '?' . http_build_query($params);
        }
    }

    // フラグメントは除去（同一ページ内リンクの差異は無視）
    $port = '';
    if (!empty($parts['port'])) {
        $default_ports = ['http' => 80, 'https' => 443];
        if (($parts['port'] ?? 0) !== ($default_ports[$scheme] ?? 0)) {
            $port = ':' . $parts['port'];
        }
    }

    return $scheme . '://' . $host . $port . $path . $query;
}

/* ============================================================
 * 2-12. URL 重複チェック
 * ============================================================ */
function skc_find_existing_by_url(string $url): ?int {
    if ($url === '') {
        return null;
    }

    $query = new WP_Query([
        'post_type'      => 'knowledge',
        'meta_key'       => '_knowledge_url',
        'meta_value'     => $url,
        'posts_per_page' => 1,
        'fields'         => 'ids',
        'post_status'    => 'publish',
    ]);

    if ($query->have_posts()) {
        return $query->posts[0];
    }

    return null;
}

/* ============================================================
 * 2-13. Slack chat.postMessage ラッパー
 * ============================================================ */
function skc_slack_post_message(string $channel, string $text, array $blocks = [], string $thread_ts = ''): bool {
    $token = defined('SLACK_BOT_TOKEN') ? SLACK_BOT_TOKEN : '';
    if ($token === '') {
        skc_log('SLACK_BOT_TOKEN is not configured');
        return false;
    }

    $body = [
        'channel' => $channel,
        'text'    => $text,
    ];
    if (!empty($blocks)) {
        $body['blocks'] = $blocks;
    }
    if ($thread_ts !== '') {
        $body['thread_ts'] = $thread_ts;
    }

    $response = wp_remote_post('https://slack.com/api/chat.postMessage', [
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json; charset=utf-8',
        ],
        'body'    => wp_json_encode($body),
        'timeout' => 10,
    ]);

    if (is_wp_error($response)) {
        skc_log('Slack postMessage failed: ' . $response->get_error_message());
        return false;
    }

    $resp_body = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($resp_body['ok'])) {
        skc_log('Slack postMessage error: ' . ($resp_body['error'] ?? 'unknown'));
        return false;
    }

    return true;
}

/**
 * Slack reactions.add — メッセージにリアクションを付ける
 */
function skc_slack_add_reaction(string $channel, string $timestamp, string $name = 'white_check_mark'): bool {
    $token = defined('SLACK_BOT_TOKEN') ? SLACK_BOT_TOKEN : '';
    if ($token === '') {
        skc_log('Slack reactions.add: SLACK_BOT_TOKEN is empty');
        return false;
    }

    $response = wp_remote_post('https://slack.com/api/reactions.add', [
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json; charset=utf-8',
        ],
        'body'    => wp_json_encode([
            'channel'   => $channel,
            'timestamp' => $timestamp,
            'name'      => $name,
        ]),
        'timeout' => 5,
    ]);

    if (is_wp_error($response)) {
        skc_log('Slack reactions.add failed: ' . $response->get_error_message());
        return false;
    }

    $resp_body = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($resp_body['ok'])) {
        skc_log('Slack reactions.add error: ' . ($resp_body['error'] ?? 'unknown'));
        return false;
    }

    return true;
}

/* ============================================================
 * 2-14. Slack Interactivity エンドポイント (/slack/interactions)
 * ============================================================ */
add_action('parse_request', function () {
    $request_uri = $_SERVER['REQUEST_URI'] ?? '';
    $path = parse_url($request_uri, PHP_URL_PATH);

    if (rtrim($path, '/') !== '/slack/interactions' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    // Slack は payload を form-encoded で送る
    // parse_request 段階では $_POST が未解析のため php://input から取得
    $raw_body = file_get_contents('php://input');

    // Slack 署名検証（raw body 全体で検証する必要がある）
    $signing_secret = defined('SLACK_SIGNING_SECRET')
        ? SLACK_SIGNING_SECRET
        : (getenv('SLACK_SIGNING_SECRET') ?: '');

    if ($signing_secret !== '') {
        if (!skc_verify_slack_signature($raw_body, $signing_secret)) {
            wp_send_json(['error' => 'Invalid signature'], 401);
            exit;
        }
    }

    // form-encoded body から payload パラメータを抽出
    parse_str($raw_body, $form_data);
    $raw_payload = $form_data['payload'] ?? '';
    if ($raw_payload === '') {
        wp_send_json(['error' => 'No payload'], 400);
        exit;
    }

    $interaction = json_decode($raw_payload, true);
    if (!is_array($interaction)) {
        wp_send_json(['error' => 'Invalid payload'], 400);
        exit;
    }

    if (($interaction['type'] ?? '') !== 'block_actions') {
        wp_send_json(['ok' => true]);
        exit;
    }

    $action = $interaction['actions'][0] ?? [];
    $action_id = $action['action_id'] ?? '';
    $response_url = $interaction['response_url'] ?? '';

    if ($action_id === 'skc_duplicate_save') {
        // 「上書きする」ボタン → 既存投稿を上書き更新
        $value = json_decode($action['value'] ?? '{}', true);
        if (!is_array($value) || empty($value['parsed'])) {
            skc_slack_respond($response_url, 'エラー: データの復元に失敗しました。');
            wp_send_json(['ok' => true]);
            exit;
        }

        $parsed      = $value['parsed'];
        $existing_id = (int) ($value['existing_id'] ?? 0);

        if ($existing_id <= 0) {
            skc_slack_respond($response_url, 'エラー: 既存投稿が見つかりません。');
            wp_send_json(['ok' => true]);
            exit;
        }

        // URL フェッチ & OGP 再取得
        $ogp = ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];
        if (($parsed['url'] ?? '') !== '') {
            if (skc_is_twitter_url($parsed['url'])) {
                $ogp = skc_fetch_twitter_ogp($parsed['url']);
            } else {
                $response = wp_remote_get($parsed['url'], [
                    'timeout'    => 10,
                    'user-agent' => SKC_OGP_USER_AGENT,
                    'sslverify'  => false,
                ]);
                if (!is_wp_error($response)) {
                    $body = wp_remote_retrieve_body($response);
                    if ($body !== '') {
                        $ogp = skc_extract_ogp($body);
                    }
                }
            }
        }

        // タイトル決定（OGP → URL フォールバック）
        $title = $ogp['title'] !== '' ? $ogp['title'] : ($parsed['url'] ?? '');

        // ジャンル再判定
        $genre = [];
        $match_text = $ogp['title'] . ' ' . $ogp['description'] . ' ' . $ogp['body_text'];
        $detected = skc_auto_detect_genre($match_text);
        if (!empty($detected)) {
            $genre = $detected;
        }

        // 既存投稿を上書き更新
        $update_result = wp_update_post([
            'ID'           => $existing_id,
            'post_title'   => sanitize_text_field($title),
            'post_content' => '',
        ], true);

        if (is_wp_error($update_result)) {
            skc_slack_respond($response_url, '上書きに失敗しました: ' . $update_result->get_error_message());
        } else {
            // 入力があったフィールドだけ更新（なければ既存値を維持）
            if (($parsed['_message_count'] ?? 0) > 0) {
                update_post_meta($existing_id, '_knowledge_message', sanitize_text_field($parsed['message'] ?? ''));
            }
            if (($parsed['_priority_count'] ?? 0) > 0) {
                update_post_meta($existing_id, '_knowledge_priority', sanitize_text_field($parsed['priority'] ?? 'Z'));
            }
            if (!empty($genre)) {
                wp_set_object_terms($existing_id, $genre, 'knowledge_genre');
            }
            if (!empty($ogp['title'])) {
                update_post_meta($existing_id, '_knowledge_url_title', sanitize_text_field($ogp['title']));
            }
            if (!empty($ogp['description'])) {
                update_post_meta($existing_id, '_knowledge_url_description', sanitize_text_field($ogp['description']));
            }
            if (!empty($ogp['image'])) {
                update_post_meta($existing_id, '_knowledge_url_image', esc_url_raw($ogp['image']));
            }
            skc_slack_respond($response_url, "上書きが完了しました。\nタイトル: {$title}");
            skc_log("Duplicate URL overwritten: post_id={$existing_id}");
        }

    } elseif ($action_id === 'skc_duplicate_cancel') {
        // 「キャンセル」ボタン
        skc_slack_respond($response_url, 'キャンセルしました。');

    }

    wp_send_json(['ok' => true]);
    exit;
});

/**
 * Slack response_url にメッセージを送信（元メッセージを置換）
 */
function skc_slack_respond(string $response_url, string $text): void {
    if ($response_url === '') {
        return;
    }
    wp_remote_post($response_url, [
        'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
        'body'    => wp_json_encode([
            'replace_original' => true,
            'text'             => $text,
        ]),
        'timeout' => 5,
    ]);
}

/* ============================================================
 * 2-15. Catch-up: サーバー停止中の未処理メッセージを一括取得
 *   WordPress 起動時に Slack conversations.history API で
 *   前回処理以降のメッセージを取得し、既存パーサで保存する。
 * ============================================================ */

/**
 * init フックで自動実行（30分に1回、transient で制御）
 * コンテナ再起動時はトランジェントをクリアして必ず実行
 */
add_action('init', 'skc_maybe_catchup', 20);

function skc_maybe_catchup(): void {
    // コンテナ再起動検知: /tmp はコンテナ再起動で消えるのでフラグとして利用
    $boot_flag = '/tmp/.skc_catchup_booted';
    if (!file_exists($boot_flag)) {
        @file_put_contents($boot_flag, time());
        delete_transient('skc_catchup_done');
    }

    if (get_transient('skc_catchup_done')) {
        return;
    }

    // Catch-up 実行中フラグ（Webhook 側でのレースコンディション防止）
    set_transient('skc_catchup_running', 1, 300);
    $count = skc_catchup_missed_messages();
    delete_transient('skc_catchup_running');
    set_transient('skc_catchup_done', 1, 30 * MINUTE_IN_SECONDS);

    if ($count > 0) {
        set_transient('skc_catchup_result', $count, 60);
    }
}

/**
 * 管理画面から手動実行トリガー
 */
add_action('admin_init', function () {
    if (!isset($_GET['skc_catchup']) || $_GET['skc_catchup'] !== '1') {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }
    check_admin_referer('skc_catchup_nonce');

    // transient をクリアして強制実行
    delete_transient('skc_catchup_done');
    $count = skc_catchup_missed_messages();
    set_transient('skc_catchup_done', 1, 30 * MINUTE_IN_SECONDS);
    set_transient('skc_catchup_result', $count, 30);

    wp_safe_redirect(admin_url('edit.php?post_type=knowledge&skc_catchup_done=1'));
    exit;
});

/**
 * 管理画面通知: catch-up 結果表示 & 手動実行ボタン
 */
add_action('admin_notices', function () {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'edit-knowledge') {
        return;
    }

    // 実行結果メッセージ
    if (isset($_GET['skc_catchup_done'])) {
        $count = get_transient('skc_catchup_result') ?: 0;
        delete_transient('skc_catchup_result');
        echo '<div class="notice notice-success is-dismissible"><p>';
        if ($count > 0) {
            echo esc_html("Catch-up 完了: {$count} 件のナレッジを取り込みました。");
        } else {
            echo 'Catch-up 完了: 未処理のメッセージはありませんでした。';
        }
        echo '</p></div>';
        return;
    }

    // 自動 catch-up の結果（起動時に取り込みがあった場合）
    $auto_count = get_transient('skc_catchup_result');
    if ($auto_count !== false && (int) $auto_count > 0) {
        delete_transient('skc_catchup_result');
        echo '<div class="notice notice-info is-dismissible"><p>';
        echo esc_html("起動時 Catch-up: {$auto_count} 件の未処理ナレッジを自動取り込みしました。");
        echo '</p></div>';
    }

    // 手動実行ボタン
    $url = wp_nonce_url(
        admin_url('edit.php?post_type=knowledge&skc_catchup=1'),
        'skc_catchup_nonce'
    );
    echo '<div class="notice notice-info"><p>';
    echo 'Slack の未取り込みメッセージを確認: ';
    echo '<a href="' . esc_url($url) . '" class="button button-small">Catch-up 実行</a>';
    echo '</p></div>';
});

/**
 * conversations.history で未処理メッセージを取得・保存
 */
function skc_catchup_missed_messages(): int {
    $token = defined('SLACK_BOT_TOKEN') ? SLACK_BOT_TOKEN : (getenv('SLACK_BOT_TOKEN') ?: '');
    if ($token === '') {
        skc_log('Catch-up: SLACK_BOT_TOKEN が未設定です');
        return 0;
    }

    $channel = defined('SLACK_TARGET_CHANNEL_ID')
        ? SLACK_TARGET_CHANNEL_ID
        : (getenv('SLACK_TARGET_CHANNEL_ID') ?: '');
    if ($channel === '') {
        skc_log('Catch-up: SLACK_TARGET_CHANNEL_ID が未設定です');
        return 0;
    }

    // 開始地点: オプション → 既存投稿の最新 ts → フォールバック（24時間前）
    $last_ts = get_option('skc_last_catchup_ts', '');

    if ($last_ts === '' || $last_ts === '0') {
        $latest_post = get_posts([
            'post_type'      => 'knowledge',
            'posts_per_page' => 1,
            'meta_key'       => '_slack_ts',
            'orderby'        => 'meta_value',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ]);
        if (!empty($latest_post)) {
            $last_ts = get_post_meta($latest_post[0], '_slack_ts', true) ?: '';
        }
    }

    // それでも空なら24時間前から
    if ($last_ts === '' || $last_ts === '0') {
        $last_ts = (string) (time() - 86400);
    }

    $saved = 0;
    $newest_ts = $last_ts;
    $cursor = null;

    do {
        $params = [
            'channel'   => $channel,
            'oldest'    => $last_ts,
            'limit'     => 100,
            'inclusive'  => 'false',
        ];
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        $api_url  = 'https://slack.com/api/conversations.history?' . http_build_query($params);
        $response = wp_remote_get($api_url, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'timeout' => 15,
        ]);

        if (is_wp_error($response)) {
            skc_log('Catch-up: API エラー - ' . $response->get_error_message());
            break;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['ok'])) {
            skc_log('Catch-up: Slack API エラー - ' . ($body['error'] ?? 'unknown'));
            break;
        }

        $messages = $body['messages'] ?? [];

        foreach ($messages as $msg) {
            // subtype があるメッセージ（join, leave 等）はスキップ
            if (isset($msg['subtype'])) {
                continue;
            }
            // Bot の投稿はスキップ
            if (isset($msg['bot_id']) || isset($msg['bot_profile'])) {
                continue;
            }

            $msg_ts = $msg['ts'] ?? '';

            // 最新 ts を追跡
            if ($msg_ts !== '' && (float) $msg_ts > (float) $newest_ts) {
                $newest_ts = $msg_ts;
            }

            // 既存の重複チェック（ts ベース）
            if ($msg_ts !== '' && skc_ts_already_processed($msg_ts)) {
                continue;
            }

            // event 風の配列を構築（既存関数との互換性）
            $event = [
                'type'    => $msg['type'] ?? 'message',
                'channel' => $channel,
                'user'    => $msg['user'] ?? '',
                'text'    => $msg['text'] ?? '',
                'ts'      => $msg_ts,
            ];

            // 対象メッセージ判定
            if (!skc_is_target_message($event)) {
                continue;
            }

            // パース → バリデーション
            $parsed = skc_parse_message($event['text']);
            $validation = skc_validate($parsed);
            if ($validation !== true) {
                skc_log("Catch-up: バリデーション失敗 ts={$msg_ts}: {$validation}");
                continue;
            }

            // URL 重複チェック（catch-up ではサイレントスキップ）
            if ($parsed['url'] !== '' && skc_find_existing_by_url($parsed['url']) !== null) {
                skc_log("Catch-up: URL 重複スキップ ts={$msg_ts}: {$parsed['url']}");
                continue;
            }

            // URL フェッチ & OGP 自動補完
            $ogp = ['title' => '', 'description' => '', 'image' => '', 'body_text' => ''];
            if ($parsed['url'] !== '') {
                if (skc_is_twitter_url($parsed['url'])) {
                    $ogp = skc_fetch_twitter_ogp($parsed['url']);
                } else {
                    $resp = wp_remote_get($parsed['url'], [
                        'timeout'    => 10,
                        'user-agent' => SKC_OGP_USER_AGENT,
                        'sslverify'  => false,
                    ]);
                    if (!is_wp_error($resp)) {
                        $html = wp_remote_retrieve_body($resp);
                        if ($html !== '') {
                            $ogp = skc_extract_ogp($html);
                        }
                    }
                }
                if ($parsed['kb'] === '' && $ogp['title'] !== '') {
                    $parsed['kb'] = $ogp['title'];
                }
                if ($parsed['kb'] === '') {
                    $parsed['kb'] = $parsed['url'];
                }
                if (empty($parsed['genre'])) {
                    $match_text = $ogp['title'] . ' ' . $ogp['description'] . ' ' . $ogp['body_text'];
                    $detected = skc_auto_detect_genre($match_text);
                    if (!empty($detected)) {
                        $parsed['genre'] = $detected;
                    }
                }
            }

            // 保存（event_id は catch-up 用の識別子）
            $event_id = 'catchup_' . $msg_ts;
            $post_id = skc_save_knowledge($parsed, $event, $event_id, $ogp);

            if (!is_wp_error($post_id)) {
                $saved++;
                skc_log("Catch-up: 保存 post_id={$post_id}, title={$parsed['kb']}");
                // 成功リアクション ✅
                if ($msg_ts !== '') {
                    skc_slack_add_reaction($channel, $msg_ts);
                }
            }
        }

        // ページネーション
        $cursor = $body['response_metadata']['next_cursor'] ?? '';
        if ($cursor === '') {
            $cursor = null;
        }
    } while ($cursor !== null);

    // 最新 ts を記録
    if ((float) $newest_ts > (float) $last_ts) {
        update_option('skc_last_catchup_ts', $newest_ts, false);
    }

    if ($saved > 0) {
        skc_log("Catch-up 完了: {$saved} 件保存");
    } else {
        skc_log('Catch-up 完了: 未処理メッセージなし');
    }

    return $saved;
}

/**
 * ts による重複チェック（catch-up 用）
 */
function skc_ts_already_processed(string $ts): bool {
    if ($ts === '') {
        return false;
    }
    $query = new WP_Query([
        'post_type'      => 'knowledge',
        'meta_key'       => '_slack_ts',
        'meta_value'     => $ts,
        'posts_per_page' => 1,
        'fields'         => 'ids',
    ]);
    return $query->have_posts();
}

/* ============================================================
 * 2-2e. 管理画面インライン編集 AJAX ハンドラ
 * ============================================================ */
add_action('wp_ajax_skc_inline_edit', function () {
    check_ajax_referer('skc_inline_edit');

    if (!current_user_can('edit_posts')) {
        wp_send_json_error('権限がありません', 403);
    }

    $post_id = (int) ($_POST['post_id'] ?? 0);
    $field   = $_POST['field'] ?? '';
    $value   = $_POST['value'] ?? '';

    if ($post_id <= 0 || get_post_type($post_id) !== 'knowledge') {
        wp_send_json_error('無効な投稿です');
    }

    if ($field === 'priority') {
        $value = strtoupper($value);
        if (!in_array($value, ['A', 'B', 'C', 'Z'], true)) {
            wp_send_json_error('無効な優先度です');
        }
        update_post_meta($post_id, '_knowledge_priority', $value);
        wp_send_json_success(['field' => 'priority', 'value' => $value]);
    } elseif ($field === 'message') {
        $value = sanitize_text_field($value);
        update_post_meta($post_id, '_knowledge_message', $value);
        wp_send_json_success(['field' => 'message', 'value' => $value]);
    } else {
        wp_send_json_error('不明なフィールドです');
    }
});

/* ============================================================
 * 2-2f. クイック編集に優先度・メッセージ欄を追加
 * ============================================================ */

// (1) クイック編集フォームに入力欄を描画
add_action('quick_edit_custom_box', function (string $column_name, string $post_type): void {
    if ($post_type !== 'knowledge') {
        return;
    }
    if ($column_name === 'knowledge_priority') {
        ?>
        <fieldset class="inline-edit-col-right" style="clear:both">
            <div class="inline-edit-col">
                <label>
                    <span class="title">優先度</span>
                    <select name="skc_priority">
                        <option value="A">A</option>
                        <option value="B">B</option>
                        <option value="C">C</option>
                        <option value="Z">Z</option>
                    </select>
                </label>
            </div>
        </fieldset>
        <?php
    }
    if ($column_name === 'knowledge_message') {
        ?>
        <fieldset class="inline-edit-col-right" style="clear:both">
            <div class="inline-edit-col">
                <label>
                    <span class="title">メッセージ</span>
                    <input type="text" name="skc_message" value="" style="width:100%">
                </label>
            </div>
        </fieldset>
        <?php
    }
}, 10, 2);

// (2) クイック編集保存時にメタ値を更新
add_action('save_post_knowledge', function (int $post_id): void {
    // 自動保存・リビジョンはスキップ
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }
    if (wp_is_post_revision($post_id)) {
        return;
    }
    if (!current_user_can('edit_post', $post_id)) {
        return;
    }

    // クイック編集からの送信時のみ（フィールドが存在する場合）
    if (isset($_POST['skc_priority'])) {
        $p = strtoupper(sanitize_text_field($_POST['skc_priority']));
        if (in_array($p, ['A', 'B', 'C', 'Z'], true)) {
            update_post_meta($post_id, '_knowledge_priority', $p);
        }
    }
    if (isset($_POST['skc_message'])) {
        update_post_meta($post_id, '_knowledge_message', sanitize_text_field($_POST['skc_message']));
    }
});

/* ============================================================
 * 2-11. ログ出力
 * ============================================================ */
function skc_log(string $message): void {
    error_log('[SlackKnowledgeCollector] ' . $message);
}

/* ============================================================
 * wp-config.php 用定数の自動定義（環境変数から）
 * ============================================================ */
add_action('plugins_loaded', function () {
    if (!defined('SLACK_SIGNING_SECRET') && getenv('SLACK_SIGNING_SECRET')) {
        define('SLACK_SIGNING_SECRET', getenv('SLACK_SIGNING_SECRET'));
    }
    if (!defined('SLACK_TARGET_CHANNEL_ID') && getenv('SLACK_TARGET_CHANNEL_ID')) {
        define('SLACK_TARGET_CHANNEL_ID', getenv('SLACK_TARGET_CHANNEL_ID'));
    }
    if (!defined('SLACK_BOT_TOKEN') && getenv('SLACK_BOT_TOKEN')) {
        define('SLACK_BOT_TOKEN', getenv('SLACK_BOT_TOKEN'));
    }
}, 1);
