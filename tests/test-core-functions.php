<?php
/**
 * slack-knowledge-collector.php のコアロジック単体テスト
 * WordPress 非依存で実行可能
 *
 * 実行: php tests/test-core-functions.php
 */

// ── WordPress スタブ（テスト用の最小定義） ─────────────────
define('ABSPATH', __DIR__ . '/../');

// get_terms スタブ（skc_auto_detect_genre テスト用）
$_test_terms = [];
function get_terms(array $args): array {
    global $_test_terms;
    return $_test_terms;
}
function is_wp_error($thing): bool { return false; }

// ── テスト対象の関数だけを読み込む ─────────────────────────
$source = file_get_contents(__DIR__ . '/../wp-content/mu-plugins/slack-knowledge-collector.php');

// skc_parse_message
if (!function_exists('skc_parse_message')) {
    preg_match('/function skc_parse_message\(.*?\n\}/s', $source, $m);
    eval($m[0] ? str_replace('function skc_parse_message', 'function skc_parse_message', $m[0]) : '');
}

// skc_validate
if (!function_exists('skc_validate')) {
    preg_match('/function skc_validate\(.*?\n\}/s', $source, $m);
    eval($m[0] ? str_replace('function skc_validate', 'function skc_validate', $m[0]) : '');
}

// skc_normalize_url
if (!function_exists('skc_normalize_url')) {
    preg_match('/function skc_normalize_url\(.*?\n\}/s', $source, $m);
    eval($m[0] ? str_replace('function skc_normalize_url', 'function skc_normalize_url', $m[0]) : '');
}

// skc_extract_ogp
if (!function_exists('skc_extract_ogp')) {
    preg_match('/function skc_extract_ogp\(.*?\n\}/s', $source, $m);
    eval($m[0] ? str_replace('function skc_extract_ogp', 'function skc_extract_ogp', $m[0]) : '');
}

// skc_auto_detect_genre
if (!function_exists('skc_auto_detect_genre')) {
    preg_match('/function skc_auto_detect_genre\(.*?\n\}/s', $source, $m);
    eval($m[0] ? str_replace('function skc_auto_detect_genre', 'function skc_auto_detect_genre', $m[0]) : '');
}

// ── テストヘルパー ─────────────────────────────────────────
$pass = 0;
$fail = 0;
$errors = [];

function assert_eq($label, $expected, $actual) {
    global $pass, $fail, $errors;
    if ($expected === $actual) {
        $pass++;
        echo "  PASS: {$label}\n";
    } else {
        $fail++;
        $msg = "  FAIL: {$label}\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true);
        $errors[] = $msg;
        echo $msg . "\n";
    }
}

function assert_true($label, $actual) {
    assert_eq($label, true, $actual);
}

function assert_contains($label, string $needle, string $haystack) {
    global $pass, $fail, $errors;
    if (str_contains($haystack, $needle)) {
        $pass++;
        echo "  PASS: {$label}\n";
    } else {
        $fail++;
        $msg = "  FAIL: {$label}\n    '{$needle}' not found in string";
        $errors[] = $msg;
        echo $msg . "\n";
    }
}

/**
 * パース → バリデーション一括ヘルパー
 * @return array ['parsed' => array, 'valid' => true|string]
 */
function pv(string $text): array {
    $parsed = skc_parse_message($text);
    return ['parsed' => $parsed, 'valid' => skc_validate($parsed)];
}

// ================================================================
echo "=== Case1: メッセージ + 優先度 + URL ===\n\n";
// ================================================================

// T1: 基本形（メッセージ → 優先度 → URL）
$r = pv("あとで読む\nA\nhttps://example.com/article");
assert_true('T1: バリデーション通過', $r['valid']);
assert_eq('T1: URL', 'https://example.com/article', $r['parsed']['url']);
assert_eq('T1: 優先度', 'A', $r['parsed']['priority']);
assert_eq('T1: メッセージ', 'あとで読む', $r['parsed']['message']);

// T2: 順番入替（URL → メッセージ → 優先度）
$r = pv("https://example.com/article\nあとで読む\nA");
assert_true('T2: 順番入替でもOK', $r['valid']);
assert_eq('T2: URL', 'https://example.com/article', $r['parsed']['url']);
assert_eq('T2: 優先度', 'A', $r['parsed']['priority']);
assert_eq('T2: メッセージ', 'あとで読む', $r['parsed']['message']);

// T3: 順番入替（優先度 → URL → メッセージ）
$r = pv("C\nhttps://example.com/urgent\n緊急で読む");
assert_true('T3: 別の順番でもOK', $r['valid']);
assert_eq('T3: URL', 'https://example.com/urgent', $r['parsed']['url']);
assert_eq('T3: 優先度', 'C', $r['parsed']['priority']);
assert_eq('T3: メッセージ', '緊急で読む', $r['parsed']['message']);

// T4: 優先度 小文字
$r = pv("メモ\nc\nhttps://example.com/test");
assert_true('T4: 小文字優先度OK', $r['valid']);
assert_eq('T4: 優先度 大文字変換', 'C', $r['parsed']['priority']);

// T5: 空行混在
$r = pv("\nこれは重要\n\nB\n\nhttps://example.com/important\n\n");
assert_true('T5: 空行混在OK', $r['valid']);
assert_eq('T5: URL', 'https://example.com/important', $r['parsed']['url']);
assert_eq('T5: 優先度', 'B', $r['parsed']['priority']);
assert_eq('T5: メッセージ', 'これは重要', $r['parsed']['message']);

echo "\n";

// ================================================================
echo "=== Case2: URL のみ ===\n\n";
// ================================================================

// T6: URL のみ → 優先度 Z（デフォルト）、メッセージ空
$r = pv("https://example.com/article");
assert_true('T6: バリデーション通過', $r['valid']);
assert_eq('T6: URL', 'https://example.com/article', $r['parsed']['url']);
assert_eq('T6: 優先度デフォルト Z', 'Z', $r['parsed']['priority']);
assert_eq('T6: メッセージ空', '', $r['parsed']['message']);

// T7: Slack <URL> 形式
$r = pv("<https://example.com/slack>");
assert_true('T7: Slack URL 形式OK', $r['valid']);
assert_eq('T7: URL抽出', 'https://example.com/slack', $r['parsed']['url']);

// T8: Slack <URL|label> 形式
$r = pv("<https://example.com/labeled|Example Site>");
assert_true('T8: Slack ラベル付URL', $r['valid']);
assert_eq('T8: URL抽出', 'https://example.com/labeled', $r['parsed']['url']);

// T9: http（非SSL）
$r = pv("http://example.com/http-url");
assert_true('T9: http URL OK', $r['valid']);
assert_eq('T9: URL', 'http://example.com/http-url', $r['parsed']['url']);

// T10: URL のみ + 空行前後
$r = pv("\n\nhttps://example.com/padded\n\n");
assert_true('T10: 前後空行OK', $r['valid']);
assert_eq('T10: URL', 'https://example.com/padded', $r['parsed']['url']);

echo "\n";

// ================================================================
echo "=== Case3: 優先度 + URL ===\n\n";
// ================================================================

// T11: 優先度 + URL（メッセージなし）
$r = pv("A\nhttps://example.com/priority");
assert_true('T11: バリデーション通過', $r['valid']);
assert_eq('T11: URL', 'https://example.com/priority', $r['parsed']['url']);
assert_eq('T11: 優先度', 'A', $r['parsed']['priority']);
assert_eq('T11: メッセージ空', '', $r['parsed']['message']);

// T12: URL + 優先度（逆順）
$r = pv("https://example.com/rev\nB");
assert_true('T12: 逆順OK', $r['valid']);
assert_eq('T12: 優先度', 'B', $r['parsed']['priority']);

// T13: 全優先度レベル A
assert_eq('T13: 優先度 A', 'A', pv("A\nhttps://example.com/a")['parsed']['priority']);

// T14: 全優先度レベル B
assert_eq('T14: 優先度 B', 'B', pv("B\nhttps://example.com/b")['parsed']['priority']);

// T15: 全優先度レベル C
assert_eq('T15: 優先度 C', 'C', pv("C\nhttps://example.com/c")['parsed']['priority']);

// T16: 全優先度レベル Z
assert_eq('T16: 優先度 Z', 'Z', pv("Z\nhttps://example.com/z")['parsed']['priority']);

echo "\n";

// ================================================================
echo "=== エラーケース: バリデーション失敗 ===\n\n";
// ================================================================

// T17: URL なし（メッセージだけ）
$r = pv("これはただのテキスト");
assert_eq('T17: URLなし → invalid_format', 'invalid_format', $r['valid']);

// T18: URL なし（メッセージ + 優先度）
$r = pv("読みたい記事\nA");
assert_eq('T18: URLなし → invalid_format', 'invalid_format', $r['valid']);

// T19: URL 2個
$r = pv("https://example.com/one\nhttps://example.com/two");
assert_eq('T19: URL2個 → invalid_format', 'invalid_format', $r['valid']);

// T20: メッセージ 2行
$r = pv("メッセージ1\nメッセージ2\nhttps://example.com/test");
assert_eq('T20: メッセージ2行 → invalid_format', 'invalid_format', $r['valid']);

// T21: 優先度 2個
$r = pv("A\nB\nhttps://example.com/test");
assert_eq('T21: 優先度2個 → invalid_format', 'invalid_format', $r['valid']);

// T22: 空テキスト
$r = pv("");
assert_eq('T22: 空テキスト → invalid_format', 'invalid_format', $r['valid']);

// T23: 空行のみ
$r = pv("\n\n\n");
assert_eq('T23: 空行のみ → invalid_format', 'invalid_format', $r['valid']);

// T24: URL + メッセージ2行 + 優先度
$r = pv("msg1\nmsg2\nA\nhttps://example.com/test");
assert_eq('T24: メッセージ2行+他 → invalid_format', 'invalid_format', $r['valid']);

// T25: URL 2個 + メッセージ
$r = pv("見たい\nhttps://a.com\nhttps://b.com");
assert_eq('T25: URL2個+メッセージ → invalid_format', 'invalid_format', $r['valid']);

// T26: 無効な URL 形式（http 始まりだがパース不能）
$r = pv("http://");
assert_eq('T26: 無効URL → url_invalid', 'url_invalid', $r['valid']);

// T27: 優先度でない1文字（D, E, S 等は無効）
$r = pv("D\nhttps://example.com/test");
// D は A/B/C/Z に含まれないのでメッセージ扱い → Case1
assert_true('T27: "D" はメッセージとして扱われる', $r['valid']);
assert_eq('T27: "D" がメッセージ', 'D', $r['parsed']['message']);
assert_eq('T27: 優先度はデフォルト Z', 'Z', $r['parsed']['priority']);

// T28: 優先度でない文字列 "AB"
$r = pv("AB\nhttps://example.com/test");
assert_true('T28: "AB" はメッセージとして扱われる', $r['valid']);
assert_eq('T28: "AB" がメッセージ', 'AB', $r['parsed']['message']);

echo "\n";

// ================================================================
echo "=== エッジケース: 行分類の境界 ===\n\n";
// ================================================================

// T29: 「c」は優先度（C として認識）
$r = pv("c\nhttps://example.com/lower");
assert_true('T29: 小文字 c は優先度', $r['valid']);
assert_eq('T29: 優先度 C', 'C', $r['parsed']['priority']);
assert_eq('T29: メッセージ空', '', $r['parsed']['message']);

// T30: 「z」は優先度（Z として認識）
$r = pv("z\nhttps://example.com/lower-z");
assert_true('T30: 小文字 z は優先度', $r['valid']);
assert_eq('T30: 優先度 Z', 'Z', $r['parsed']['priority']);

// T31: 「b」は優先度
$r = pv("b\nhttps://example.com/lower-b");
assert_true('T31: 小文字 b は優先度', $r['valid']);
assert_eq('T31: 優先度 B', 'B', $r['parsed']['priority']);

// T32: 日本語メッセージが正しくメッセージとして分類される
$r = pv("これは日本語のメッセージです\nhttps://example.com/jp\nA");
assert_true('T32: 日本語メッセージ', $r['valid']);
assert_eq('T32: メッセージ', 'これは日本語のメッセージです', $r['parsed']['message']);
assert_eq('T32: 優先度', 'A', $r['parsed']['priority']);

// T33: URLにクエリパラメータ付き（正規化でキーがソートされる）
$r = pv("https://example.com/search?q=test&lang=ja");
assert_true('T33: クエリ付きURL', $r['valid']);
assert_eq('T33: URL正規化（ソート済）', 'https://example.com/search?lang=ja&q=test', $r['parsed']['url']);

// T34: URLにフラグメント付き（正規化でフラグメント除去）
$r = pv("https://example.com/page#section");
assert_true('T34: フラグメント付きURL', $r['valid']);
assert_eq('T34: URL正規化（フラグメント除去）', 'https://example.com/page', $r['parsed']['url']);

// T35: Slack <URL> + メッセージ + 優先度
$r = pv("参考記事\nA\n<https://example.com/slack-url>");
assert_true('T35: Slack形式+他フィールド', $r['valid']);
assert_eq('T35: URL', 'https://example.com/slack-url', $r['parsed']['url']);
assert_eq('T35: メッセージ', '参考記事', $r['parsed']['message']);
assert_eq('T35: 優先度', 'A', $r['parsed']['priority']);

// T36: パース結果の内部カウント確認
$parsed = skc_parse_message("msg\nA\nhttps://example.com");
assert_eq('T36: _url_count', 1, $parsed['_url_count']);
assert_eq('T36: _priority_count', 1, $parsed['_priority_count']);
assert_eq('T36: _message_count', 1, $parsed['_message_count']);

// T37: URL 0個の内部カウント
$parsed = skc_parse_message("just text");
assert_eq('T37: _url_count 0', 0, $parsed['_url_count']);
assert_eq('T37: _message_count 1', 1, $parsed['_message_count']);

// T38: URL 2個の内部カウント
$parsed = skc_parse_message("https://a.com\nhttps://b.com");
assert_eq('T38: _url_count 2', 2, $parsed['_url_count']);
assert_eq('T38: url 空（2個の場合セットされない）', '', $parsed['url']);

echo "\n";

// ================================================================
echo "=== 旧フォーマット拒否テスト ===\n\n";
// ================================================================

// T39: 旧 kb: 形式はエラーになること
$r = pv("kb: AIの最新動向\nurl: https://example.com\npriority: A");
// kb: 行はメッセージとして分類、url: 行もメッセージ、priority: 行もメッセージ
// → メッセージ3個 + URL 0個 → invalid_format
assert_eq('T39: 旧kb:形式 → invalid_format', 'invalid_format', $r['valid']);

// T40: 旧 簡略形式（URL始まり + 無効な優先度 S）
// S は A/B/C/Z に含まれないので、メッセージ扱い → Case1 として成立
$r = pv("https://example.com\nS");
assert_true('T40: URL+S → Case1（メッセージとして認識）', $r['valid']);
assert_eq('T40: "S" はメッセージ', 'S', $r['parsed']['message']);

echo "\n";

// ================================================================
echo "=== skc_extract_ogp テスト ===\n\n";
// ================================================================

// T41: OGP メタ付き HTML
$html = <<<HTML
<html>
<head>
<meta property="og:title" content="OGPタイトル">
<meta property="og:description" content="OGPの説明文です">
<meta property="og:image" content="https://example.com/image.jpg">
<title>HTMLタイトル</title>
</head>
<body>
<nav>ナビゲーション</nav>
<main>
<h1>本文の見出し</h1>
<p>これは本文テキストです。AIや機械学習について解説しています。</p>
</main>
<script>var x = 1;</script>
<footer>フッター</footer>
</body>
</html>
HTML;

$ogp = skc_extract_ogp($html);
assert_eq('T41: og:title 取得', 'OGPタイトル', $ogp['title']);
assert_eq('T41: og:description 取得', 'OGPの説明文です', $ogp['description']);
assert_eq('T41: og:image 取得', 'https://example.com/image.jpg', $ogp['image']);
assert_contains('T41: body_text に本文含む', '本文テキスト', $ogp['body_text']);

// T42: OGP なし → <title> フォールバック
$html2 = '<html><head><title>フォールバックタイトル</title></head><body><p>テスト本文</p></body></html>';
$ogp2 = skc_extract_ogp($html2);
assert_eq('T42: title フォールバック', 'フォールバックタイトル', $ogp2['title']);

// T43: content が先の meta タグ
$html3 = '<html><head><meta content="逆順タイトル" property="og:title"></head><body></body></html>';
$ogp3 = skc_extract_ogp($html3);
assert_eq('T43: content先順の og:title', '逆順タイトル', $ogp3['title']);

// T44: body_text から script/nav/footer が除去されている
assert_eq('T44: script 除去', false, str_contains($ogp['body_text'], 'var x'));
assert_eq('T44: nav 除去', false, str_contains($ogp['body_text'], 'ナビゲーション'));
assert_eq('T44: footer 除去', false, str_contains($ogp['body_text'], 'フッター'));

echo "\n";

// ================================================================
echo "=== skc_auto_detect_genre テスト ===\n\n";
// ================================================================

$_test_terms = [
    (object)['name' => 'AI', 'description' => 'AI,人工知能,機械学習,LLM,GPT,Claude,深層学習,ニューラル,生成AI,ChatGPT,自然言語処理,NLP'],
    (object)['name' => '法務', 'description' => '法務,契約,法律,コンプライアンス,規約,知的財産,特許,商標,利用規約,個人情報,GDPR,訴訟'],
    (object)['name' => '教育', 'description' => '教育,研修,学習,トレーニング,eラーニング,セミナー,ワークショップ,オンボーディング,スキル,資格,カリキュラム'],
    (object)['name' => 'インフラ', 'description' => 'インフラ,サーバー,AWS,Azure,GCP,Docker,Kubernetes,CI,CD,ネットワーク,クラウド,SRE,監視,デプロイ,Terraform'],
    (object)['name' => '雑談', 'description' => '雑談,雑記,日記,つぶやき,メモ,ポエム,感想,ふりかえり,KPT,よもやま'],
    (object)['name' => 'その他', 'description' => ''],
];

// T45: AI 関連テキスト
$genres = skc_auto_detect_genre('ChatGPTとClaudeを使ったAI機械学習の最新動向。LLMの活用事例。');
assert_eq('T45: AI ジャンル検出', 'AI', $genres[0] ?? '');

// T46: 法務テキスト
$genres = skc_auto_detect_genre('契約書の法務レビューとコンプライアンス対応について');
assert_eq('T46: 法務ジャンル検出', '法務', $genres[0] ?? '');

// T47: マッチなし
$genres = skc_auto_detect_genre('今日の天気は晴れです');
assert_eq('T47: マッチなし → 空配列', [], $genres);

// T48: 空テキスト
$genres = skc_auto_detect_genre('');
assert_eq('T48: 空テキスト → 空配列', [], $genres);

// T49: 大文字小文字無視
$genres = skc_auto_detect_genre('gpt and claude are popular llm tools for nlp');
assert_eq('T49: 大小文字無視でAI検出', 'AI', $genres[0] ?? '');

echo "\n";

// ================================================================
echo "=== 統合テスト: 実際の Slack 投稿シミュレーション ===\n\n";
// ================================================================

// T50: Case1 実運用パターン（メッセージ → URL → 優先度）
$r = pv("Claude Code の使い方まとめ\nhttps://docs.anthropic.com/claude-code\nA");
assert_true('T50: 実運用 Case1', $r['valid']);
assert_eq('T50: メッセージ', 'Claude Code の使い方まとめ', $r['parsed']['message']);
assert_eq('T50: URL', 'https://docs.anthropic.com/claude-code', $r['parsed']['url']);
assert_eq('T50: 優先度', 'A', $r['parsed']['priority']);

// T51: Case2 実運用パターン（URL のみペースト）
$r = pv("<https://zenn.dev/articles/12345|zenn.dev>");
assert_true('T51: 実運用 Case2', $r['valid']);
assert_eq('T51: URL', 'https://zenn.dev/articles/12345', $r['parsed']['url']);
assert_eq('T51: 優先度デフォルト Z', 'Z', $r['parsed']['priority']);
assert_eq('T51: メッセージ空', '', $r['parsed']['message']);

// T52: Case3 実運用パターン（優先度 + URL）
$r = pv("A\n<https://github.com/anthropics/claude-code>");
assert_true('T52: 実運用 Case3', $r['valid']);
assert_eq('T52: 優先度', 'A', $r['parsed']['priority']);
assert_eq('T52: URL', 'https://github.com/anthropics/claude-code', $r['parsed']['url']);
assert_eq('T52: メッセージ空', '', $r['parsed']['message']);

// T53: エラー実運用パターン（URL忘れ）
$r = pv("これ面白かった！");
assert_eq('T53: URLなし → エラー', 'invalid_format', $r['valid']);

// T54: エラー実運用パターン（雑談2行）
$r = pv("今日の会議\n議事録はこちら");
assert_eq('T54: メッセージ2行URLなし → エラー', 'invalid_format', $r['valid']);

// T55: kb フィールドは常に空（OGP で後から埋まる）
$r = pv("メモ\nhttps://example.com\nA");
assert_eq('T55: kb は空のまま', '', $r['parsed']['kb']);

// T56: genre / tags は空配列（OGP で後から判定される）
$r = pv("https://example.com");
assert_eq('T56: genre 空配列', [], $r['parsed']['genre']);
assert_eq('T56: tags 空配列', [], $r['parsed']['tags']);

echo "\n";

// ================================================================
echo "=== URL 正規化テスト ===\n\n";
// ================================================================

// T57: 末尾スラッシュ除去
assert_eq('T57: 末尾スラッシュ除去', 'https://example.com/page', skc_normalize_url('https://example.com/page/'));

// T58: ルートはスラッシュ維持
assert_eq('T58: ルート "/" 維持', 'https://example.com/', skc_normalize_url('https://example.com/'));

// T59: UTMパラメータ除去
assert_eq('T59: utm_source 除去', 'https://example.com/article', skc_normalize_url('https://example.com/article?utm_source=twitter&utm_medium=social'));

// T60: fbclid 除去
assert_eq('T60: fbclid 除去', 'https://example.com/post', skc_normalize_url('https://example.com/post?fbclid=abc123'));

// T61: 非トラッキングパラメータは保持
assert_eq('T61: id パラメータ保持', 'https://example.com/search?id=42&q=test', skc_normalize_url('https://example.com/search?q=test&id=42&utm_source=google'));

// T62: www. は維持（除去するとアクセスできないサイトがある）
assert_eq('T62: www. 維持', 'https://www.example.com/page', skc_normalize_url('https://www.example.com/page'));

// T63: フラグメント除去
assert_eq('T63: フラグメント除去', 'https://example.com/page', skc_normalize_url('https://example.com/page#section'));

// T64: パーサ経由で正規化が適用される
$r = pv("https://example.com/article/?utm_source=twitter&fbclid=abc");
assert_true('T64: パーサ経由で正規化', $r['valid']);
assert_eq('T64: 正規化済みURL', 'https://example.com/article', $r['parsed']['url']);

// T65: 同じページの異なる表記が同じURLに正規化される（www.有無は別URL扱い）
$url1 = skc_normalize_url('https://example.com/page/');
$url2 = skc_normalize_url('https://example.com/page?utm_source=slack');
$url3 = skc_normalize_url('https://example.com/page#section2');
assert_eq('T65: 末尾/+UTM = 正規化後一致', $url1, $url2);
assert_eq('T65: フラグメント違い = 正規化後一致', $url1, $url3);

// T66: 空URL
assert_eq('T66: 空URL → 空', '', skc_normalize_url(''));

// T67: gclid 除去
assert_eq('T67: gclid 除去', 'https://example.com/ad', skc_normalize_url('https://example.com/ad?gclid=xyz&gad_source=1'));

echo "\n";

// ================================================================
// 結果サマリー
// ================================================================
echo "========================================\n";
echo "結果: {$pass} passed, {$fail} failed\n";
echo "========================================\n";

if (!empty($errors)) {
    echo "\n失敗したテスト:\n";
    foreach ($errors as $e) {
        echo $e . "\n";
    }
}

exit($fail > 0 ? 1 : 0);
