<?php
if (!defined('ABSPATH')) exit;

final class JL_WP_Plugins_Pack_Content_Audit {
    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_jl_content_audit_csv', [$this, 'csv']);
    }

    public function menu() {
        add_management_page('Content Audit', 'JL Content Audit', 'manage_options', 'jl-content-audit', [$this, 'page']);
    }

    private function filters() {
        $words = isset($_GET['words']) && is_string($_GET['words']) ? sanitize_text_field(wp_unslash($_GET['words'])) : 'I, me, my, mine, myself';
        $terms = array_slice(array_values(array_filter(array_map('trim', explode(',', $words)), static function ($v) { return $v !== ''; })), 0, 50);
        return [
            'words' => $words,
            'terms' => $terms,
            'cat' => isset($_GET['cat']) && is_scalar($_GET['cat']) ? absint($_GET['cat']) : 0,
            'tag' => isset($_GET['tag_id']) && is_scalar($_GET['tag_id']) ? absint($_GET['tag_id']) : 0,
        ];
    }

    private function rows($f) {
        if (!$f['terms']) return;
        $pattern = '/(?<![\p{L}\p{N}_])(?:' . implode('|', array_map(static function ($v) { return preg_quote($v, '/'); }, $f['terms'])) . ')(?![\p{L}\p{N}_])/iu';
        $args = ['post_type'=>'post', 'post_status'=>'publish', 'posts_per_page'=>100, 'orderby'=>'ID', 'order'=>'ASC', 'ignore_sticky_posts'=>true, 'no_found_rows'=>true, 'suppress_filters'=>true, 'update_post_meta_cache'=>false, 'update_post_term_cache'=>false];
        if ($f['cat']) $args['cat'] = $f['cat'];
        if ($f['tag']) $args['tag_id'] = $f['tag'];
        for ($page=1; ; $page++) {
            $args['paged'] = $page;
            $posts = get_posts($args);
            foreach ($posts as $post) {
                if (!current_user_can('edit_post', $post->ID)) continue;
                $raw = preg_replace('~<(pre|code|script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $post->post_content);
                $raw = preg_replace('~</(?:p|div|li|h[1-6]|blockquote)>|<br\s*/?>~i', "\n", $raw);
                $plain = html_entity_decode(wp_strip_all_tags(strip_shortcodes($raw)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $sentences = preg_split('/(?<=[.!?])\s+|\R+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
                $matches = [];
                $count = 0;
                foreach ($sentences ?: [] as $sentence) {
                    $sentence = trim($sentence);
                    $n = preg_match_all($pattern, $sentence);
                    if ($n) {
                        $count += $n;
                        $matches[] = $sentence;
                    }
                }
                if ($count) yield ['post'=>$post, 'count'=>$count, 'matches'=>$matches, 'pattern'=>$pattern];
            }
            if (count($posts) < 100) break;
        }
    }

    private function highlight($sentence, $pattern) {
        $parts = preg_split($pattern, $sentence);
        preg_match_all($pattern, $sentence, $hits);
        $out = '';
        foreach ($parts as $i=>$part) {
            $out .= esc_html($part);
            if (isset($hits[0][$i])) $out .= '<mark>' . esc_html($hits[0][$i]) . '</mark>';
        }
        return $out;
    }

    public function page() {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        $f = $this->filters();
        echo '<div class="wrap"><h1>JL Content Audit</h1><p>Read-only audit of published posts. Choose your AI automation tag to narrow the scan. Code blocks are excluded; quoted prose may still match.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="jl-content-audit"><p><label for="jl-audit-words">Words or phrases (comma separated)</label><br><input class="regular-text" id="jl-audit-words" name="words" value="' . esc_attr($f['words']) . '"></p><p><label for="jl-audit-cat">Category </label>';
        wp_dropdown_categories(['id'=>'jl-audit-cat','name'=>'cat','show_option_all'=>'All categories','hide_empty'=>true,'hierarchical'=>true,'selected'=>$f['cat']]);
        echo ' <label for="jl-audit-tag">Tag </label>';
        wp_dropdown_categories(['taxonomy'=>'post_tag','id'=>'jl-audit-tag','name'=>'tag_id','show_option_all'=>'All tags','hide_empty'=>true,'selected'=>$f['tag']]);
        echo '</p><input type="hidden" name="jl_scan" value="1">';
        submit_button('Scan posts');
        echo '</form>';
        if (!isset($_GET['jl_scan'])) { echo '</div>'; return; }
        $url = wp_nonce_url(add_query_arg(['action'=>'jl_content_audit_csv','words'=>$f['words'],'cat'=>$f['cat'],'tag_id'=>$f['tag']], admin_url('admin-post.php')), 'jl_content_audit_csv');
        echo '<p><a class="button" href="' . esc_url($url) . '">Export CSV</a></p><table class="widefat striped"><thead><tr><th>Post</th><th>Published</th><th>Matches</th><th>Matching passages</th></tr></thead><tbody>';
        $total=0; $count=0;
        foreach ($this->rows($f) as $row) {
            $p=$row['post']; $count++; $total += $row['count'];
            echo '<tr><td><a href="' . esc_url(get_edit_post_link($p->ID)) . '">' . esc_html($p->post_title) . '</a></td><td>' . esc_html(get_the_date('', $p)) . '</td><td>' . esc_html((string)$row['count']) . '</td><td>';
            foreach ($row['matches'] as $sentence) echo '<p>' . $this->highlight($sentence, $row['pattern']) . '</p>';
            echo '</td></tr>';
        }
        if (!$count) echo '<tr><td colspan="4">No matching posts.</td></tr>';
        echo '</tbody></table><p>' . esc_html("$count matching posts; $total occurrences.") . '</p></div>';
    }

    private function csv_safe($v) {
        $v = (string)$v;
        return preg_match('/^[\s]*[=+@-]|^[\t\r\n]/u', $v) ? "'" . $v : $v;
    }

    public function csv() {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        check_admin_referer('jl_content_audit_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="jl-content-audit.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Post ID','Title','Published','Occurrences','Matching passages','Edit URL'], ',', '"', '');
        foreach ($this->rows($this->filters()) as $row) {
            $p=$row['post'];
            fputcsv($out, array_map([$this,'csv_safe'], [$p->ID,$p->post_title,$p->post_date,$row['count'],implode("\n",$row['matches']),get_edit_post_link($p->ID,'raw')]), ',', '"', '');
        }
        fclose($out);
        exit;
    }
}
