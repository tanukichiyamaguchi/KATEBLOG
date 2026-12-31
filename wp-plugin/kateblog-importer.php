<?php
/**
 * Plugin Name: KATEBLOG Importer
 * Description: GitHubリポジトリから記事HTMLを取得してWordPressに自動投稿するプラグイン
 * Version: 3.9.0
 * Author: ケイトステージラッシュ蒲田西口店
 */

if (!defined('ABSPATH')) exit;

// ========================================
// プラグイン自動アップデート（GitHub から最新版を自動取得）
// ========================================
add_filter('pre_set_site_transient_update_plugins', function($transient) {
    if (empty($transient->checked)) return $transient;

    $plugin_slug = plugin_basename(__FILE__);
    $current_version = '3.9.0';

    // GitHubから最新バージョンを確認
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $remote_url = "https://raw.githubusercontent.com/{$repo}/{$branch}/wp-plugin/kateblog-importer.php";

    $response = wp_remote_get($remote_url, array(
        'timeout' => 10,
        'headers' => array('User-Agent' => 'KATEBLOG-Updater/1.0'),
    ));

    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
        $remote_content = wp_remote_retrieve_body($response);
        if (preg_match('/Version:\s*([\d.]+)/', $remote_content, $m)) {
            $remote_version = $m[1];
            if (version_compare($remote_version, $current_version, '>')) {
                $zip_url = "https://raw.githubusercontent.com/{$repo}/{$branch}/wp-plugin/kateblog-importer.zip";
                $transient->response[$plugin_slug] = (object) array(
                    'slug'        => 'kateblog-importer',
                    'new_version' => $remote_version,
                    'package'     => $zip_url,
                    'url'         => "https://github.com/{$repo}",
                );
            }
        }
    }

    return $transient;
});

// アップデート情報画面
add_filter('plugins_api', function($result, $action, $args) {
    if ($action !== 'plugin_information' || !isset($args->slug) || $args->slug !== 'kateblog-importer') {
        return $result;
    }
    return (object) array(
        'name'          => 'KATEBLOG Importer',
        'slug'          => 'kateblog-importer',
        'version'       => '3.9.0',
        'author'        => 'ケイトステージラッシュ蒲田西口店',
        'homepage'      => 'https://github.com/tanukichiyamaguchi/KATEBLOG',
        'sections'      => array('description' => 'GitHubリポジトリから記事を自動インポートするプラグイン'),
    );
}, 10, 3);

// 自動アップデートを有効化
add_filter('auto_update_plugin', function($update, $item) {
    if (isset($item->slug) && $item->slug === 'kateblog-importer') {
        return true; // 常に自動アップデート
    }
    return $update;
}, 10, 2);

// ========================================
// 自動インポート（WP-Cron）
// ========================================

// Cron スケジュール登録（1時間ごと）
add_filter('cron_schedules', function($schedules) {
    $schedules['kateblog_hourly'] = array(
        'interval' => 3600,
        'display'  => 'KATEBLOG: 1時間ごと',
    );
    return $schedules;
});

// プラグイン有効化時にCronを登録
register_activation_hook(__FILE__, function() {
    if (!wp_next_scheduled('kateblog_auto_import_hook')) {
        wp_schedule_event(time(), 'kateblog_hourly', 'kateblog_auto_import_hook');
    }
});

// プラグイン無効化時にCronを解除
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('kateblog_auto_import_hook');
});

// 自動インポート実行
add_action('kateblog_auto_import_hook', 'kateblog_auto_import');

function kateblog_auto_import() {
    // タイムアウト防止（20記事×6画像のダウンロードに時間がかかるため）
    if (function_exists('set_time_limit')) {
        set_time_limit(600); // 10分
    }

    kateblog_refresh_salon();
    $log = kateblog_apply_updates();

    $files = kateblog_fetch_github_files();
    if (isset($files['error']) || empty($files)) $files = array();

    foreach ($files as $file) {
        $filename = $file['name'];
        $slug = str_replace('.html', '', $filename);

        // スラッグで既存投稿を検索（「投稿」「ブログ」両方、ゴミ箱も含めて重複防止）
        $existing = get_posts(array(
            'name'        => $slug,
            'post_type'   => array('post', 'blog'),
            'post_status' => array('publish', 'draft', 'future', 'pending', 'private', 'trash'),
            'numberposts' => 1,
        ));
        if (!empty($existing)) {
            continue;
        }

        // ブリーフJSONから投稿日を取得
        $brief = kateblog_fetch_brief($slug);
        $publish_date = '';
        $publish_time = '11:00';
        if ($brief && !empty($brief['publishDate'])) {
            $publish_date = $brief['publishDate'];
        }
        if ($brief && !empty($brief['publishTime'])) {
            $publish_time = $brief['publishTime'];
        }

        // インポート実行
        $result = kateblog_import_article($file['download_url'], $publish_date, $publish_time);

        if (isset($result['success']) && $result['success']) {
            $pt = isset($result['post_type']) ? $result['post_type'] : '?';
            $log[] = "✅ {$filename} → {$result['title']} (ID:{$result['post_id']}, type:{$pt}, {$result['status']})";
        } else {
            $log[] = "❌ {$filename} → " . ($result['error'] ?? 'unknown error');
        }
    }

    // ログを保存
    if (!empty($log)) {
        $existing_log = get_option('kateblog_import_log', array());
        $existing_log[] = array(
            'date' => current_time('Y-m-d H:i:s'),
            'entries' => $log,
        );
        if (count($existing_log) > 20) {
            $existing_log = array_slice($existing_log, -20);
        }
        update_option('kateblog_import_log', $existing_log);
    }
}

// GitHubからブリーフJSONを取得
function kateblog_fetch_brief($slug) {
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $token = get_option('kateblog_github_token', '');

    $url = "https://raw.githubusercontent.com/{$repo}/{$branch}/briefs/{$slug}.json";
    $args = array(
        'headers' => array('User-Agent' => 'KATEBLOG-Importer/2.0'),
        'timeout' => 15,
    );
    if ($token) {
        $args['headers']['Authorization'] = "Bearer {$token}";
    }

    $response = wp_remote_get($url, $args);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return null;
    }

    return json_decode(wp_remote_retrieve_body($response), true);
}

// ========================================
// 記事ページの表示: 先に答え・よくある質問・お店の情報・構造化データ
//   ・質問と答えは、記事HTMLの FAQ（JSON-LD）から作る。画面に出すものと構造化データが必ず同じになる
//   ・お店の情報は salon.json の "display"。GitHub で直すと、1時間以内に全部の記事に反映される
// ========================================

// GitHub の JSON を読む（読めない時は null）
function kateblog_fetch_json($path) {
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $body = kateblog_fetch_file_content("https://raw.githubusercontent.com/{$repo}/{$branch}/{$path}");
    $data = $body ? json_decode($body, true) : null;
    return is_array($data) ? $data : null;
}

// お店の情報を取り込む。読めない時や形が違う時は、前回の内容を残す
function kateblog_refresh_salon() {
    $salon = kateblog_fetch_json('salon.json');
    if (!empty($salon['display']['name']) && !empty($salon['display']['rows'])) {
        update_option('kateblog_salon_display', $salon['display'], false);
    }
}

// 記事の質問と答え（array(array('q' => 質問, 'a' => 答え), ...)）
function kateblog_faq_items($post_id) {
    $data = json_decode((string) get_post_meta($post_id, '_kateblog_faq_jsonld', true), true);
    $items = array();
    foreach (isset($data['mainEntity']) ? (array) $data['mainEntity'] : array() as $entity) {
        $q = isset($entity['name']) ? trim(wp_strip_all_tags($entity['name'])) : '';
        $a = isset($entity['acceptedAnswer']['text']) ? trim(wp_strip_all_tags($entity['acceptedAnswer']['text'])) : '';
        if ($q !== '' && $a !== '') $items[] = array('q' => $q, 'a' => $a);
    }
    return $items;
}

// 本文にもう書いてある質問は、もう一度出さない
function kateblog_faq_html($post_id, $content) {
    $body = preg_replace('/\s+/u', '', html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8'));
    $html = '';
    foreach (kateblog_faq_items($post_id) as $item) {
        if (mb_strpos($body, preg_replace('/\s+/u', '', $item['q'])) !== false) continue;
        $html .= '<h3>' . esc_html($item['q']) . "</h3>\n<p>" . esc_html($item['a']) . "</p>\n";
    }
    if ($html === '') return '';
    // 本文に「よくある質問」の見出しがある記事では、見出しの言葉を変える
    $title = preg_match('/よくある質問[^<]*<\/h2>/u', $content) ? 'ほかによく聞かれること' : 'よくある質問';
    return "\n<h2>{$title}</h2>\n" . $html;
}

function kateblog_salon_html() {
    $d = get_option('kateblog_salon_display');
    if (empty($d['name']) || empty($d['rows'])) return '';
    $html = "\n<h2>お店の情報</h2>\n";
    if (!empty($d['lead'])) $html .= '<p>' . esc_html($d['lead']) . "</p>\n";
    $html .= "<table>\n<tr><th>店名</th><td>" . esc_html($d['name']) . "</td></tr>\n";
    foreach ((array) $d['rows'] as $row) {
        if (is_array($row) && count($row) === 2) {
            $html .= '<tr><th>' . esc_html($row[0]) . '</th><td>' . esc_html($row[1]) . "</td></tr>\n";
        }
    }
    return $html . "</table>\n";
}

add_filter('the_content', function($content) {
    if (!is_singular('blog') || !in_the_loop() || !is_main_query()) return $content;
    $id = get_the_ID();
    $answer = trim((string) get_post_meta($id, '_kateblog_answer', true));
    $faq = kateblog_faq_html($id, $content);
    if ($answer === '' && $faq === '') return $content; // このプラグインで入れた記事だけ

    $after = $faq . kateblog_salon_html();
    // 「あわせて読みたい」の前に入れる。無い記事は最後に足す
    $pos = preg_match('/(?:<p>\s*)?<!-- KATEBLOG_RELATED -->/u', $content, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($content);
    $content = substr($content, 0, $pos) . $after . substr($content, $pos);

    if ($answer !== '') {
        $content = '<p class="kateblog-answer"><strong>先に答えから</strong><br>' . esc_html($answer) . "</p>\n" . $content;
    }
    return $content;
}, 20);

add_action('wp_head', function() {
    if (!is_singular(array('post', 'blog'))) return;
    $id = get_queried_object_id();
    $items = kateblog_faq_items($id);
    $answer = trim((string) get_post_meta($id, '_kateblog_answer', true));
    if (!$items && $answer === '') return;

    $data = array();
    if ($items) {
        $entities = array();
        foreach ($items as $item) {
            $entities[] = array(
                '@type' => 'Question',
                'name' => $item['q'],
                'acceptedAnswer' => array('@type' => 'Answer', 'text' => $item['a']),
            );
        }
        $data[] = array('@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities);
    }
    $url = get_permalink($id);
    $salon = get_option('kateblog_salon_display');
    // #salon は、全ページに出ているお店の構造化データ（BeautySalon）の @id
    $org = array(
        '@type' => 'BeautySalon',
        '@id' => home_url('/#salon'),
        'name' => !empty($salon['name']) ? $salon['name'] : get_bloginfo('name'),
        'url' => home_url('/'),
    );
    $data[] = array_filter(array(
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        '@id' => $url . '#article',
        'mainEntityOfPage' => $url,
        'headline' => wp_strip_all_tags(get_the_title($id)),
        'description' => (string) get_post_meta($id, '_aioseo_description', true),
        'image' => (string) get_the_post_thumbnail_url($id, 'full'),
        'datePublished' => get_post_time('c', false, $id),
        'dateModified' => get_post_modified_time('c', false, $id),
        'inLanguage' => 'ja',
        'author' => $org,
        'publisher' => $org,
    ));
    foreach ($data as $d) {
        echo '<script type="application/ld+json">' . wp_json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n";
    }
});

// トップページの「よくあるご質問」（テーマオプションのフリースペース）を、質問と答えの構造化データにする。
// 画面に出ている文をそのまま読むので、画面と構造化データが食い違わない
function kateblog_front_faq_items() {
    $opt = get_option('dp_options');
    $blocks = is_array($opt) && isset($opt['contents_builder']) && is_array($opt['contents_builder']) ? $opt['contents_builder'] : array();
    $items = array();
    foreach ($blocks as $block) {
        if (!is_array($block) || empty($block['free_space']) || !is_string($block['free_space'])) continue;
        if (array_key_exists('show_content', $block) && !$block['show_content']) continue; // 表示しない設定のブロック
        preg_match_all('/<h3 class="title">\s*Q[.．]\s*(.*?)<\/h3>.*?<p class="desc">\s*A[.．]\s*(.*?)<\/p>/su', $block['free_space'], $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $q = trim(wp_strip_all_tags($x[1]));
            $a = trim(wp_strip_all_tags($x[2]));
            if ($q !== '' && $a !== '') $items[] = array('q' => $q, 'a' => $a);
        }
    }
    return $items;
}

add_action('wp_head', function() {
    if (!is_front_page()) return;
    $entities = array();
    foreach (kateblog_front_faq_items() as $item) {
        $entities[] = array(
            '@type' => 'Question',
            'name' => $item['q'],
            'acceptedAnswer' => array('@type' => 'Answer', 'text' => $item['a']),
        );
    }
    if (!$entities) return;
    $data = array('@context' => 'https://schema.org', '@type' => 'FAQPage', '@id' => home_url('/#faq'), 'inLanguage' => 'ja', 'mainEntity' => $entities);
    echo '<script type="application/ld+json">' . wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n";
});

// 記事の説明文。AIOSEO は本文の最初の数十文字を使っていたので、記事に付けた説明文に替える
add_filter('aioseo_description', function($description) {
    if (!is_singular('blog')) return $description;
    $meta = trim((string) get_post_meta(get_queried_object_id(), '_aioseo_description', true));
    return $meta !== '' ? $meta : $description;
});

// ========================================
// 公開済みの記事を、GitHub の原稿で書き換える
//   output/_update.json の "slugs" にある記事だけを、"version" ごとに1回ずつ書き換える。
//   URL・公開日・画像はそのまま。書き換える前の内容は残し、管理画面から元に戻せる。
//   {"version": "2027-01-05", "slugs": ["記事のスラッグ"], "new_images": ["画像も入れ替える記事"]}
// ========================================
define('KATEBLOG_UPDATES_PER_RUN', 10); // 1回に書き換える本数（残りは次の1時間に）

function kateblog_find_post($slug) {
    $found = get_posts(array(
        'name'        => $slug,
        'post_type'   => 'blog',
        'post_status' => array('publish', 'future', 'draft', 'pending', 'private'),
        'numberposts' => 1,
    ));
    return $found ? $found[0] : null;
}

function kateblog_apply_updates() {
    $list = kateblog_fetch_json('output/_update.json');
    if (empty($list['version']) || empty($list['slugs']) || !is_array($list['slugs'])) return array();
    $version = (string) $list['version'];
    if (get_option('kateblog_update_paused') === $version) return array(); // 元に戻したあとは、もう書き換えない

    $log = array();
    $count = 0;
    foreach ($list['slugs'] as $slug) {
        if ($count >= KATEBLOG_UPDATES_PER_RUN) break;
        $post = kateblog_find_post($slug);
        if (!$post || get_post_meta($post->ID, '_kateblog_updated_version', true) === $version) continue;

        // うまくいかない記事が、ほかの記事の書き換えを止めないように、3回だめなら次の version まで飛ばす
        $tries = get_post_meta($post->ID, '_kateblog_update_tries', true);
        $tries = isset($tries[$version]) ? (int) $tries[$version] : 0;
        if ($tries >= 3) continue;

        $count++;
        $new_images = isset($list['new_images']) && in_array($slug, (array) $list['new_images'], true);
        $error = kateblog_update_article($post, $slug, $version, $new_images);
        if ($error === '') {
            delete_post_meta($post->ID, '_kateblog_update_tries');
            $log[] = "🔄 {$slug} を書き換えました";
        } else {
            update_post_meta($post->ID, '_kateblog_update_tries', array($version => $tries + 1));
            $log[] = "❌ {$slug} の書き換え → {$error}（" . ($tries + 1) . '回目）';
        }
    }
    return $log;
}

// 1本を書き換える。成功なら空文字、だめなら理由を返す（その時は記事に触らない）
function kateblog_update_article($post, $slug, $version, $new_images = false) {
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $html = kateblog_fetch_file_content("https://raw.githubusercontent.com/{$repo}/{$branch}/output/{$slug}.html");
    $meta = $html ? kateblog_extract_meta($html) : array();
    if (empty($meta['title']) || !isset($meta['slug']) || $meta['slug'] !== $slug) return '原稿を読めませんでした';

    list($content, $jsonld) = kateblog_split_jsonld(kateblog_strip_meta($html));
    if (mb_strlen(wp_strip_all_tags($content)) < 300) return '原稿が短すぎます';

    // 画像の場所（%%IMAGE_1%% など）に、今の記事の画像を順番どおりに入れる
    preg_match_all('/%%IMAGE_(\d+)%%/', $content, $holders);
    preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/i', $post->post_content, $images);
    $uploaded = array();
    if (!$new_images && count($holders[1]) !== count($images[1])) {
        return '画像の数が違います（原稿 ' . count($holders[1]) . '・今の記事 ' . count($images[1]) . '）';
    }
    foreach ($holders[1] as $i => $number) {
        if ($new_images) {
            $tmp = kateblog_download_github_image($slug, intval($number) - 1);
            $att_id = $tmp ? kateblog_upload_image($tmp, $meta['title']) : null;
            if ($tmp) @unlink($tmp);
            if (!$att_id) {
                foreach ($uploaded as $id) wp_delete_attachment($id, true);
                return "画像{$number}を入れられませんでした";
            }
            $uploaded[] = $att_id;
            $src = wp_get_attachment_url($att_id);
        } else {
            $src = $images[1][$i];
        }
        $content = str_replace("%%IMAGE_{$number}%%", $src, $content);
    }

    if (!get_post_meta($post->ID, '_kateblog_previous', true)) {
        update_post_meta($post->ID, '_kateblog_previous', wp_slash(array(
            'title'       => $post->post_title,
            'content'     => $post->post_content,
            'thumbnail'   => get_post_thumbnail_id($post->ID),
            'answer'      => (string) get_post_meta($post->ID, '_kateblog_answer', true),
            'faq'         => (string) get_post_meta($post->ID, '_kateblog_faq_jsonld', true),
            'description' => (string) get_post_meta($post->ID, '_aioseo_description', true),
        )));
    }
    $result = kateblog_write_post(array('ID' => $post->ID, 'post_title' => $meta['title'], 'post_content' => $content));
    if (is_wp_error($result)) return $result->get_error_message();

    if ($uploaded) set_post_thumbnail($post->ID, $uploaded[0]);
    if (isset($meta['category'])) kateblog_set_category($post->ID, $meta['category']);
    kateblog_save_article_meta($post->ID, $meta, $jsonld);
    update_post_meta($post->ID, '_kateblog_updated_version', $version);
    return '';
}

// 自分の原稿を書き込む時は、ボタンの飾り（style）が WordPress の自動の掃除で消えないようにする
function kateblog_write_post($data) {
    kses_remove_filters();
    $result = empty($data['ID']) ? wp_insert_post(wp_slash($data), true) : wp_update_post(wp_slash($data), true);
    kses_init();
    return $result;
}

// 分類（まつ毛・眉毛・美容情報）を付ける。もう付いている記事はそのまま
// （wp_insert_post の tax_input は、だれもログインしていない自動の取り込みでは無視される）
function kateblog_set_category($post_id, $category_id) {
    foreach (get_object_taxonomies('blog', 'names') as $taxonomy) {
        if (strpos($taxonomy, 'cat') === false) continue;
        if (!wp_get_object_terms($post_id, $taxonomy, array('fields' => 'ids'))) {
            wp_set_object_terms($post_id, array((int) $category_id), $taxonomy);
        }
        return;
    }
}

// 直前の書き換えを、すべての記事で元に戻す。戻した本数を返す
function kateblog_restore_previous() {
    $posts = get_posts(array('post_type' => 'blog', 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_kateblog_previous'));
    foreach ($posts as $post) {
        $prev = get_post_meta($post->ID, '_kateblog_previous', true);
        update_option('kateblog_update_paused', get_post_meta($post->ID, '_kateblog_updated_version', true), false);
        kateblog_write_post(array('ID' => $post->ID, 'post_title' => $prev['title'], 'post_content' => $prev['content']));
        if ($prev['thumbnail']) set_post_thumbnail($post->ID, $prev['thumbnail']);
        update_post_meta($post->ID, '_kateblog_answer', wp_slash($prev['answer']));
        update_post_meta($post->ID, '_kateblog_faq_jsonld', wp_slash($prev['faq']));
        update_post_meta($post->ID, '_aioseo_description', wp_slash($prev['description']));
        delete_post_meta($post->ID, '_kateblog_previous');
        delete_post_meta($post->ID, '_kateblog_updated_version');
    }
    return count($posts);
}

// ========================================
// CTAボタンの動的スタイル（本文の<style>はWPに除去されるため、ここで出力）
//   ・ホバーで浮き上がる ・シャイン（光沢が走る） ・予約ボタンは glow パルスで誘目
// ========================================
add_action('wp_head', function() {
    if (!is_singular(array('post', 'blog'))) return;
    ?>
<style id="kateblog-cta-style">
/* 記事のいちばん上に出す「先に答えから」 */
.kateblog-answer{background:#fff8fa;border:1px solid #f3d6e0;border-radius:12px;padding:14px 16px;}
.kateblog-answer strong{color:#c43f74;}
.kateblog-cta-line,.kateblog-cta-booking{position:relative;overflow:hidden;border:0;box-sizing:border-box;max-width:100%;text-align:center;line-height:1.4;text-shadow:0 1px 1px rgba(0,0,0,.18);-webkit-tap-highlight-color:transparent;will-change:transform,box-shadow;transition:transform .12s ease,box-shadow .12s ease,filter .12s ease;}
/* LINEボタンの公式アイコン（白・本文の<svg>はWPに除去されるためCSSで付与） */
.kateblog-cta-line::before{content:"";flex:0 0 auto;width:22px;height:22px;margin-right:9px;background:url("data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0iI2ZmZmZmZiI+PHBhdGggZD0iTTE5LjM2NSA5Ljg2M2MuMzQ5IDAgLjYzLjI4NS42My42MzEgMCAuMzQ1LS4yODEuNjMtLjYzLjYzSDE3LjYxdjEuMTI1aDEuNzU1Yy4zNDkgMCAuNjMuMjgzLjYzLjYzIDAgLjM0NC0uMjgxLjYyOS0uNjMuNjI5aC0yLjM4NmMtLjM0NSAwLS42MjctLjI4NS0uNjI3LS42MjlWOC4xMDhjMC0uMzQ1LjI4Mi0uNjMuNjI3LS42M2gyLjM4NmMuMzQ5IDAgLjYzLjI4NS42My42MyAwIC4zNDktLjI4MS42My0uNjMuNjNIMTcuNjF2MS4xMjVoMS43NTV6bS0zLjg1NSAzLjAxNmMwIC4yNy0uMTc0LjUxLS40MzIuNTk2LS4wNjQuMDIxLS4xMzMuMDMxLS4xOTkuMDMxLS4yMTEgMC0uMzkxLS4wOS0uNTEtLjI1bC0yLjQ0My0zLjMxN3YyLjk0YzAgLjM0NC0uMjc5LjYyOS0uNjMxLjYyOS0uMzQ2IDAtLjYyNi0uMjg1LS42MjYtLjYyOVY4LjEwOGMwLS4yNy4xNzMtLjUxLjQzLS41OTUuMDYtLjAyMy4xMzYtLjAzMy4xOTQtLjAzMy4xOTUgMCAuMzc1LjEwNC40OTUuMjU0bDIuNDYyIDMuMzNWOC4xMDhjMC0uMzQ1LjI4Mi0uNjMuNjMtLjYzLjM0NSAwIC42My4yODUuNjMuNjN2NC43NzF6bS01Ljc0MSAwYzAgLjM0NC0uMjgyLjYyOS0uNjMxLjYyOS0uMzQ1IDAtLjYyNy0uMjg1LS42MjctLjYyOVY4LjEwOGMwLS4zNDUuMjgyLS42My42MjctLjYzLjM0OSAwIC42MzEuMjg1LjYzMS42M3Y0Ljc3MXptLTIuNDY2LjYyOUg0LjkxN2MtLjM0NSAwLS42My0uMjg1LS42My0uNjI5VjguMTA4YzAtLjM0NS4yODUtLjYzLjYzLS42My4zNDggMCAuNjMuMjg1LjYzLjYzdjQuMTQxaDEuNzU2Yy4zNDggMCAuNjI5LjI4My42MjkuNjMgMCAuMzQ0LS4yODEuNjI5LS42MjkuNjI5TTI0IDEwLjMxNEMyNCA0Ljk0MyAxOC42MTUuNTcyIDEyIC41NzJTMCA0Ljk0MyAwIDEwLjMxNGMwIDQuODExIDQuMjcgOC44NDIgMTAuMDM1IDkuNjA4LjM5MS4wODIuOTIzLjI1OCAxLjA1OC41OS4xMi4zMDEuMDc5Ljc2Ni4wMzggMS4wOGwtLjE2NCAxLjAyYy0uMDQ1LjMwMS0uMjQgMS4xODYgMS4wNDkuNjQ1IDEuMjkxLS41MzkgNi45MTYtNC4wNzggOS40MzYtNi45NzVDMjMuMTc2IDE0LjM5MyAyNCAxMi40NTggMjQgMTAuMzE0Ii8+PC9zdmc+") center/contain no-repeat;}
/* 記事のパステルに馴染む配色（LINE=ラベンダー / 予約=ローズ）。立体ボタン＋光るパルス */
.kateblog-cta-line{animation:kateblog-glow-line 2s ease-in-out infinite;}
.kateblog-cta-booking{animation:kateblog-glow-book 2s ease-in-out infinite;}
@keyframes kateblog-glow-line{0%,100%{box-shadow:0 6px 0 #6a4bb0,0 10px 18px rgba(130,101,207,.38),inset 0 2px 0 rgba(255,255,255,.40)}50%{box-shadow:0 6px 0 #6a4bb0,0 14px 34px rgba(130,101,207,.72),inset 0 2px 0 rgba(255,255,255,.40)}}
@keyframes kateblog-glow-book{0%,100%{box-shadow:0 6px 0 #bf3a6e,0 10px 18px rgba(223,77,134,.40),inset 0 2px 0 rgba(255,255,255,.40)}50%{box-shadow:0 6px 0 #bf3a6e,0 14px 34px rgba(223,77,134,.74),inset 0 2px 0 rgba(255,255,255,.40)}}
/* ホバーで浮き上がり、グローを強める */
.kateblog-cta-line:hover{transform:translateY(-2px);filter:brightness(1.05);box-shadow:0 8px 0 #6a4bb0,0 20px 38px rgba(130,101,207,.68),inset 0 2px 0 rgba(255,255,255,.45)!important;}
.kateblog-cta-booking:hover{transform:translateY(-2px);filter:brightness(1.05);box-shadow:0 8px 0 #bf3a6e,0 20px 38px rgba(223,77,134,.70),inset 0 2px 0 rgba(255,255,255,.45)!important;}
/* クリックでグッと押し込む（厚みが沈む） */
.kateblog-cta-line:active,.kateblog-cta-booking:active{transform:translateY(5px);filter:brightness(.98);box-shadow:0 1px 0 rgba(0,0,0,.22),0 3px 8px rgba(0,0,0,.28),inset 0 2px 0 rgba(255,255,255,.30)!important;}
/* 光沢が走るシャイン */
.kateblog-cta-line::after,.kateblog-cta-booking::after{content:"";position:absolute;top:0;left:-130%;width:55%;height:100%;background:linear-gradient(90deg,transparent,rgba(255,255,255,.50),transparent);transform:skewX(-20deg);animation:kateblog-shine 3.4s ease-in-out infinite;pointer-events:none;}
.kateblog-cta-booking::after{animation-delay:1.7s;}
@keyframes kateblog-shine{0%{left:-130%}55%{left:160%}100%{left:160%}}
@media (prefers-reduced-motion:reduce){.kateblog-cta-line,.kateblog-cta-booking,.kateblog-cta-line::after,.kateblog-cta-booking::after{animation:none!important}}
</style>
    <?php
});

// ========================================
// 管理画面
// ========================================

// 管理画面メニュー追加
add_action('admin_menu', function() {
    add_menu_page(
        'KATEBLOG Importer',
        'KATEBLOG',
        'manage_options',
        'kateblog-importer',
        'kateblog_render_page',
        'dashicons-download',
        30
    );
});

// 設定の登録
add_action('admin_init', function() {
    register_setting('kateblog_settings', 'kateblog_github_repo');
    register_setting('kateblog_settings', 'kateblog_github_branch');
    register_setting('kateblog_settings', 'kateblog_github_token');
});

// メタ情報をHTMLコメントから抽出
function kateblog_extract_meta($html) {
    $meta = array();
    if (preg_match('/<!--\s*TITLE:\s*(.+?)\s*-->/', $html, $m)) $meta['title'] = $m[1];
    if (preg_match('/<!--\s*META:\s*(.+?)\s*-->/', $html, $m)) $meta['description'] = $m[1];
    if (preg_match('/<!--\s*KEYWORD:\s*(.+?)\s*-->/', $html, $m)) $meta['keyword'] = $m[1];
    if (preg_match('/<!--\s*CATEGORY:\s*(\d+)\s*-->/', $html, $m)) $meta['category'] = intval($m[1]);
    if (preg_match('/<!--\s*SLUG:\s*(.+?)\s*-->/', $html, $m)) $meta['slug'] = $m[1];
    if (preg_match('/<!--\s*ANSWER:\s*(.+?)\s*-->/', $html, $m)) $meta['answer'] = $m[1];
    return $meta;
}

// 本文と FAQ の構造化データ（JSON-LD）を分ける。戻り値は array(本文, JSON-LD)
function kateblog_split_jsonld($content) {
    $pattern = '/<script\s+type=["\']application\/ld\+json["\']>([\s\S]*?)<\/script>/i';
    $jsonld = preg_match($pattern, $content, $m) ? trim($m[1]) : '';
    return array(trim(preg_replace($pattern, '', $content)), $jsonld);
}

// 記事に付ける情報（説明文・先に出す答え・よくある質問）を保存する
function kateblog_save_article_meta($post_id, $meta, $jsonld) {
    if (!empty($meta['description'])) {
        update_post_meta($post_id, '_aioseo_description', wp_slash($meta['description']));
    }
    if (!empty($meta['answer'])) {
        update_post_meta($post_id, '_kateblog_answer', wp_slash($meta['answer']));
    }
    if ($jsonld !== '') {
        update_post_meta($post_id, '_kateblog_faq_jsonld', wp_slash($jsonld));
    }
}

// メタコメントを本文から除去
function kateblog_strip_meta($html) {
    return trim(preg_replace('/<!--\s*(TITLE|META|KEYWORD|CATEGORY|SLUG|ANSWER|IMG_\w+):\s*.+?\s*-->\n?/', '', $html));
}

// GitHubからファイル一覧を取得
function kateblog_fetch_github_files() {
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $token = get_option('kateblog_github_token', '');

    $url = "https://api.github.com/repos/{$repo}/contents/output?ref={$branch}";
    $args = array(
        'headers' => array(
            'Accept' => 'application/vnd.github.v3+json',
            'User-Agent' => 'KATEBLOG-Importer/1.0',
        ),
        'timeout' => 30,
    );
    if ($token) {
        $args['headers']['Authorization'] = "Bearer {$token}";
    }

    $response = wp_remote_get($url, $args);
    if (is_wp_error($response)) {
        return array('error' => $response->get_error_message());
    }

    $body = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($body)) {
        return array('error' => 'GitHub APIからの応答が不正です');
    }

    // HTMLファイルのみ
    $files = array();
    foreach ($body as $file) {
        if (isset($file['name']) && preg_match('/\.html$/', $file['name'])) {
            $files[] = array(
                'name' => $file['name'],
                'download_url' => $file['download_url'],
                'sha' => $file['sha'],
            );
        }
    }
    return $files;
}

// GitHubからファイル内容を取得
function kateblog_fetch_file_content($download_url) {
    $token = get_option('kateblog_github_token', '');
    $args = array(
        'headers' => array('User-Agent' => 'KATEBLOG-Importer/1.0'),
        'timeout' => 30,
    );
    if ($token) {
        $args['headers']['Authorization'] = "Bearer {$token}";
    }

    $response = wp_remote_get($download_url, $args);
    if (is_wp_error($response)) return null;
    return wp_remote_retrieve_body($response);
}

// SVG画像を生成（sharpの代替：PHP GD）
function kateblog_generate_image($heading, $article_title) {
    $width = 1200;
    $height = 630;

    // テーマカラー選択
    $colors = kateblog_select_theme($article_title);

    $img = imagecreatetruecolor($width, $height);
    imagesavealpha($img, true);

    // グラデーション背景
    $from = kateblog_hex_to_rgb($colors['from']);
    $to = kateblog_hex_to_rgb($colors['to']);
    for ($x = 0; $x < $width; $x++) {
        $ratio = $x / $width;
        $r = intval($from[0] + ($to[0] - $from[0]) * $ratio);
        $g = intval($from[1] + ($to[1] - $from[1]) * $ratio);
        $b = intval($from[2] + ($to[2] - $from[2]) * $ratio);
        $color = imagecolorallocate($img, $r, $g, $b);
        imageline($img, $x, 0, $x, $height, $color);
    }

    // テキスト描画
    $white = imagecolorallocate($img, 255, 255, 255);
    $font = __DIR__ . '/NotoSansJP-Bold.ttf';

    if (file_exists($font)) {
        // フォントファイルがある場合
        $font_size = 36;
        $lines = kateblog_wrap_text($heading, 16);
        $line_height = 60;
        $total_height = count($lines) * $line_height;
        $start_y = ($height - $total_height) / 2;

        foreach ($lines as $i => $line) {
            $bbox = imagettfbbox($font_size, 0, $font, $line);
            $text_width = $bbox[2] - $bbox[0];
            $x = ($width - $text_width) / 2;
            $y = $start_y + ($i + 1) * $line_height;
            imagettftext($img, $font_size, 0, $x, $y, $white, $font, $line);
        }

        // サロン名
        $salon_size = 18;
        $salon = 'ケイトステージラッシュ蒲田西口店';
        $bbox = imagettfbbox($salon_size, 0, $font, $salon);
        $salon_width = $bbox[2] - $bbox[0];
        imagettftext($img, $salon_size, 0, ($width - $salon_width) / 2, $start_y + $total_height + 80, $white, $font, $salon);
    } else {
        // フォントファイルがない場合は簡易描画
        $text = mb_substr($heading, 0, 30);
        imagestring($img, 5, $width / 2 - strlen($text) * 4, $height / 2 - 10, $text, $white);
    }

    // 一時ファイルに保存
    $tmp = wp_tempnam('kateblog_img_') . '.png';
    imagepng($img, $tmp);
    imagedestroy($img);

    return $tmp;
}

function kateblog_hex_to_rgb($hex) {
    $hex = ltrim($hex, '#');
    return array(
        hexdec(substr($hex, 0, 2)),
        hexdec(substr($hex, 2, 2)),
        hexdec(substr($hex, 4, 2)),
    );
}

function kateblog_select_theme($title) {
    $themes = array(
        array('triggers' => array('まつ毛パーマ', 'パリジェンヌ', 'ラッシュリフト'), 'from' => '#1a1a4e', 'to' => '#6b3fa0'),
        array('triggers' => array('アイブロウ', '眉毛'), 'from' => '#5c3d1e', 'to' => '#c9a84c'),
        array('triggers' => array('まつ毛ケア', '美容液', 'トリートメント'), 'from' => '#d4456b', 'to' => '#e8a0b4'),
        array('triggers' => array('蒲田', '大田区'), 'from' => '#1a7a6d', 'to' => '#4ecdc4'),
    );
    foreach ($themes as $theme) {
        foreach ($theme['triggers'] as $t) {
            if (mb_strpos($title, $t) !== false) {
                return array('from' => $theme['from'], 'to' => $theme['to']);
            }
        }
    }
    return array('from' => '#e07850', 'to' => '#f5c4a1');
}

function kateblog_wrap_text($text, $max) {
    $lines = array();
    $current = '';
    for ($i = 0; $i < mb_strlen($text); $i++) {
        $current .= mb_substr($text, $i, 1);
        if (mb_strlen($current) >= $max) {
            $lines[] = $current;
            $current = '';
        }
    }
    if ($current) $lines[] = $current;
    return $lines;
}

// 画像をWordPressにアップロード
function kateblog_upload_image($image_path, $alt_text) {
    require_once(ABSPATH . 'wp-admin/includes/media.php');
    require_once(ABSPATH . 'wp-admin/includes/file.php');
    require_once(ABSPATH . 'wp-admin/includes/image.php');

    $file_array = array(
        'name' => basename($image_path),
        'tmp_name' => $image_path,
    );

    $attachment_id = media_handle_sideload($file_array, 0);
    if (is_wp_error($attachment_id)) {
        return null;
    }

    update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt_text);
    return $attachment_id;
}

// GitHubから事前生成済み画像をダウンロード
function kateblog_download_github_image($slug, $image_index) {
    $repo = get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG');
    $branch = get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB');
    $token = get_option('kateblog_github_token', '');

    $url = "https://raw.githubusercontent.com/{$repo}/{$branch}/output/images-{$slug}/image-{$image_index}.png";
    $args = array(
        'headers' => array('User-Agent' => 'KATEBLOG-Importer/1.0'),
        'timeout' => 30,
    );
    if ($token) {
        $args['headers']['Authorization'] = "Bearer {$token}";
    }

    $response = wp_remote_get($url, $args);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return null;
    }

    $tmp = wp_tempnam('kateblog_img_') . '.png';
    file_put_contents($tmp, wp_remote_retrieve_body($response));
    return $tmp;
}

// 記事をインポート
function kateblog_import_article($download_url, $publish_date = '', $publish_time = '11:00') {
    if (function_exists('set_time_limit')) {
        set_time_limit(120); // 1記事あたり2分
    }
    $html = kateblog_fetch_file_content($download_url);
    if (!$html) return array('error' => 'ファイルの取得に失敗しました');

    $meta = kateblog_extract_meta($html);
    if (empty($meta['title'])) return array('error' => 'タイトルが見つかりません');

    // scriptタグはWPが取り除いて中身が文字で残るので、先に分けておく
    list($content, $jsonld) = kateblog_split_jsonld(kateblog_strip_meta($html));
    $slug = isset($meta['slug']) ? $meta['slug'] : '';

    // GitHubから事前生成済みの画像をダウンロードして置換
    preg_match_all('/<h2[^>]*>(.*?)<\/h2>/i', $content, $h2_matches);
    $image_index = 1;

    if (!empty($h2_matches[1])) {
        foreach ($h2_matches[1] as $heading) {
            $clean_heading = strip_tags($heading);
            $placeholder = "%%IMAGE_{$image_index}%%";

            if (strpos($content, $placeholder) !== false && $slug) {
                // sharp で生成済みの画像を GitHub からダウンロード（0始まり）
                $tmp_image = kateblog_download_github_image($slug, $image_index - 1);

                if ($tmp_image) {
                    $att_id = kateblog_upload_image($tmp_image, $clean_heading);

                    if ($att_id) {
                        $img_url = wp_get_attachment_url($att_id);
                        $content = str_replace($placeholder, $img_url, $content);

                        if ($image_index === 1) {
                            $featured_image_id = $att_id;
                        }
                    }
                    @unlink($tmp_image);
                }
            }
            $image_index++;
        }
    }

    // 投稿者を「ケイトステージラッシュ」に設定
    $author_id = 0;
    $author_user = get_user_by('login', 'katestage');
    if (!$author_user) {
        // display_nameで検索
        $users = get_users(array('search' => '*ケイトステージラッシュ*', 'search_columns' => array('display_name')));
        if (!empty($users)) {
            $author_id = $users[0]->ID;
        }
    } else {
        $author_id = $author_user->ID;
    }
    // 見つからなければ現在のユーザー
    if (!$author_id) {
        $author_id = get_current_user_id();
    }

    // 投稿作成（カスタム投稿タイプ「ブログ」に投稿）
    $post_data = array(
        'post_type'    => 'blog',
        'post_title'   => $meta['title'],
        'post_content' => $content,
        'post_status'  => 'draft',
        'post_author'  => $author_id,
        'post_name'    => isset($meta['slug']) ? $meta['slug'] : '',
    );

    if ($publish_date) {
        $datetime = $publish_date . ' ' . $publish_time . ':00';
        $post_data['post_date'] = $datetime;
        $post_data['post_status'] = 'future';
    }

    $post_id = kateblog_write_post($post_data);
    if (is_wp_error($post_id)) {
        return array('error' => $post_id->get_error_message());
    }

    // アイキャッチ設定
    if (isset($featured_image_id)) {
        set_post_thumbnail($post_id, $featured_image_id);
    }

    if (isset($meta['category'])) kateblog_set_category($post_id, $meta['category']);
    kateblog_save_article_meta($post_id, $meta, $jsonld);
    if (!empty($meta['keyword'])) {
        update_post_meta($post_id, '_aioseo_keyphrases', json_encode(array(
            'focus' => array('keyphrase' => $meta['keyword'], 'score' => 0),
            'additional' => array(),
        )));
    }

    // 投稿タイプが正しく設定されたか確認
    $created_post = get_post($post_id);
    $actual_type = $created_post ? $created_post->post_type : 'unknown';

    return array(
        'success' => true,
        'post_id' => $post_id,
        'title' => $meta['title'],
        'status' => $post_data['post_status'],
        'post_type' => $actual_type,
        'edit_url' => admin_url("post.php?post={$post_id}&action=edit"),
    );
}

// 管理画面の描画
function kateblog_render_page() {
    // POSTアクション処理
    $message = '';
    if (isset($_POST['kateblog_action']) && check_admin_referer('kateblog_action')) {
        if ($_POST['kateblog_action'] === 'import') {
            $url = sanitize_text_field($_POST['file_url']);
            $date = sanitize_text_field($_POST['publish_date']);
            $time = sanitize_text_field($_POST['publish_time']);
            $result = kateblog_import_article($url, $date, $time ?: '11:00');
            if (isset($result['error'])) {
                $message = '<div class="notice notice-error"><p>エラー: ' . esc_html($result['error']) . '</p></div>';
            } else {
                $message = '<div class="notice notice-success"><p>✅ 投稿完了: <a href="' . esc_url($result['edit_url']) . '">' . esc_html($result['title']) . '</a> (ステータス: ' . esc_html($result['status']) . ')</p></div>';
            }
        }
        if ($_POST['kateblog_action'] === 'run_auto_import') {
            kateblog_auto_import();
            $message = '<div class="notice notice-success"><p>✅ 自動インポートを実行しました。下のログを確認してください。</p></div>';
        }
        if ($_POST['kateblog_action'] === 'restore_previous') {
            $restored = kateblog_restore_previous();
            $message = '<div class="notice notice-success"><p>✅ ' . intval($restored) . '本を、書き換える前の内容に戻しました。</p></div>';
        }
        if ($_POST['kateblog_action'] === 'clean_and_import') {
            // 「投稿」と「ブログ」の両方から既存記事を全て削除してからインポート
            $github_files = kateblog_fetch_github_files();
            $deleted_count = 0;
            if (!isset($github_files['error'])) {
                foreach ($github_files as $gf) {
                    $s = str_replace('.html', '', $gf['name']);
                    // 「投稿」(post) から削除
                    $old_posts = get_posts(array(
                        'name' => $s,
                        'post_type' => 'post',
                        'post_status' => array('publish','draft','future','pending','private','trash'),
                        'numberposts' => -1,
                    ));
                    foreach ($old_posts as $op) {
                        wp_delete_post($op->ID, true);
                        $deleted_count++;
                    }
                    // 「ブログ」(blog) から削除
                    $old_blogs = get_posts(array(
                        'name' => $s,
                        'post_type' => 'blog',
                        'post_status' => array('publish','draft','future','pending','private','trash'),
                        'numberposts' => -1,
                    ));
                    foreach ($old_blogs as $ob) {
                        wp_delete_post($ob->ID, true);
                        $deleted_count++;
                    }
                }
            }
            kateblog_auto_import();
            $message = '<div class="notice notice-success"><p>✅ 既存記事' . $deleted_count . '件を削除し、「ブログ」に全記事を再インポートしました。</p></div>';
        }
        if ($_POST['kateblog_action'] === 'save_settings') {
            update_option('kateblog_github_repo', sanitize_text_field($_POST['kateblog_github_repo']));
            update_option('kateblog_github_branch', sanitize_text_field($_POST['kateblog_github_branch']));
            update_option('kateblog_github_token', sanitize_text_field($_POST['kateblog_github_token']));
            $message = '<div class="notice notice-success"><p>設定を保存しました。</p></div>';
        }
    }

    $files = kateblog_fetch_github_files();
    ?>
    <div class="wrap">
        <h1>KATEBLOG Importer</h1>
        <?php echo $message; ?>

        <h2>GitHub設定</h2>
        <form method="post">
            <?php wp_nonce_field('kateblog_action'); ?>
            <input type="hidden" name="kateblog_action" value="save_settings">
            <table class="form-table">
                <tr><th>リポジトリ</th><td><input type="text" name="kateblog_github_repo" value="<?php echo esc_attr(get_option('kateblog_github_repo', 'tanukichiyamaguchi/KATEBLOG')); ?>" class="regular-text"></td></tr>
                <tr><th>ブランチ</th><td><input type="text" name="kateblog_github_branch" value="<?php echo esc_attr(get_option('kateblog_github_branch', 'claude/blog-automation-system-YsyOB')); ?>" class="regular-text"></td></tr>
                <tr><th>GitHub Token（任意）</th><td><input type="password" name="kateblog_github_token" value="<?php echo esc_attr(get_option('kateblog_github_token', '')); ?>" class="regular-text"><p class="description">プライベートリポジトリの場合に必要</p></td></tr>
            </table>
            <?php submit_button('設定を保存'); ?>
        </form>

        <hr>
        <h2>自動インポート</h2>
        <p>GitHubに新しい記事がプッシュされると、<strong>1時間以内に自動的に下書き保存</strong>されます。<br>
        ブリーフJSONに投稿日が設定されている場合は、予約投稿として保存されます。</p>
        <?php
        $next_run = wp_next_scheduled('kateblog_auto_import_hook');
        $imported = get_option('kateblog_imported_files', array());
        ?>
        <?php
        // 既存のKATEBLOG投稿数を取得
        $kateblog_posts = get_posts(array(
            'post_type' => 'blog',
            'post_status' => array('publish', 'draft', 'future', 'pending', 'private'),
            'meta_key' => '_kateblog_faq_jsonld',
            'numberposts' => -1,
        ));
        // _kateblog_faq_jsonldがない場合もあるので、スラッグベースでカウント
        $all_slugs = array();
        if (!empty($files) && !isset($files['error'])) {
            foreach ($files as $f) {
                $s = str_replace('.html', '', $f['name']);
                $exists = get_posts(array('name' => $s, 'post_type' => 'blog', 'post_status' => array('publish','draft','future','pending','private'), 'numberposts' => 1));
                if (!empty($exists)) $all_slugs[] = $s;
            }
        }
        ?>
        <table class="form-table">
            <tr><th>ステータス</th><td><?php echo $next_run ? '✅ 有効（1時間ごと）' : '❌ 無効'; ?></td></tr>
            <tr><th>次回実行</th><td><?php echo $next_run ? date('Y-m-d H:i:s', $next_run + get_option('gmt_offset') * 3600) : '-'; ?></td></tr>
            <tr><th>GitHub上の記事</th><td><?php echo (!empty($files) && !isset($files['error'])) ? count($files) : 0; ?>本</td></tr>
            <tr><th>インポート済み</th><td><?php echo count($all_slugs); ?>本（スラッグで重複チェック済み）</td></tr>
        </table>

        <form method="post" style="margin-bottom:20px;">
            <?php wp_nonce_field('kateblog_action'); ?>
            <input type="hidden" name="kateblog_action" value="run_auto_import">
            <button type="submit" class="button button-primary">今すぐ自動インポートを実行</button>
        </form>
        <?php
        $update_list = kateblog_fetch_json('output/_update.json');
        $restorable = count(get_posts(array('post_type' => 'blog', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_kateblog_previous')));
        ?>
        <h3>公開済みの記事の書き換え</h3>
        <p>GitHubの <code>output/_update.json</code> に書いた記事を、1時間に<?php echo KATEBLOG_UPDATES_PER_RUN; ?>本ずつ書き換えます（URL・公開日・画像はそのまま）。<br>
        今の指示: <?php echo $update_list && !empty($update_list['slugs']) ? esc_html($update_list['version']) . '（' . count($update_list['slugs']) . '本）' : 'なし'; ?>／書き換え済みで、元に戻せる記事: <?php echo intval($restorable); ?>本</p>
        <?php if ($restorable): ?>
        <form method="post" style="margin-bottom:20px;">
            <?php wp_nonce_field('kateblog_action'); ?>
            <input type="hidden" name="kateblog_action" value="restore_previous">
            <button type="submit" class="button">書き換える前の内容に戻す</button>
        </form>
        <?php endif; ?>
        <form method="post" style="margin-bottom:20px;">
            <?php wp_nonce_field('kateblog_action'); ?>
            <input type="hidden" name="kateblog_action" value="clean_and_import">
            <button type="submit" class="button" style="color:#d63638;" onclick="return confirm('既存のKATEBLOG記事を全て削除して再インポートします。よろしいですか？');">全記事を削除して再インポート</button>
            <p class="description">重複が発生した場合にお使いください。既存のKATEBLOG記事を全て削除してからインポートし直します。</p>
        </form>

        <?php
        $log = get_option('kateblog_import_log', array());
        if (!empty($log)): ?>
            <h3>インポートログ</h3>
            <div style="max-height:300px;overflow-y:auto;background:#f9f9f9;padding:10px;border:1px solid #ddd;">
            <?php foreach (array_reverse($log) as $entry): ?>
                <p><strong><?php echo esc_html($entry['date']); ?></strong></p>
                <ul>
                <?php foreach ($entry['entries'] as $line): ?>
                    <li><?php echo esc_html($line); ?></li>
                <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <hr>
        <h2>手動インポート（GitHub output/）</h2>
        <?php if (isset($files['error'])): ?>
            <div class="notice notice-error"><p><?php echo esc_html($files['error']); ?></p></div>
        <?php elseif (empty($files)): ?>
            <p>outputディレクトリにHTMLファイルがありません。</p>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped">
                <thead><tr><th>ファイル名</th><th>投稿日（空欄＝下書き）</th><th>時刻</th><th>操作</th></tr></thead>
                <tbody>
                <?php foreach ($files as $file): ?>
                    <tr>
                        <td><?php echo esc_html($file['name']); ?></td>
                        <td>
                            <form method="post" style="display:inline;">
                                <?php wp_nonce_field('kateblog_action'); ?>
                                <input type="hidden" name="kateblog_action" value="import">
                                <input type="hidden" name="file_url" value="<?php echo esc_attr($file['download_url']); ?>">
                                <input type="date" name="publish_date" value="" style="width:150px;">
                        </td>
                        <td><input type="text" name="publish_time" value="11:00" style="width:80px;"></td>
                        <td><button type="submit" class="button button-primary">インポート</button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}
