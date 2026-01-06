<?php
/*
Plugin Name: Cloudflare Smart Auto Purge
Description: Cloudflare 缓存自动化清理工具。支持文章发布/更新、删除及评论状态实时联动清理。适用于Cloudflare全站缓存自动清除。
Version: 2.1
Author: Huilang
Author URI: https://huilang.me
*/

// 防止直接访问文件
if (!defined('ABSPATH')) exit;

/**
 * 类名：CF_Purge_Service
 * 功能：负责与 Cloudflare API 进行底层通信
 */
class CF_Purge_Service {
    private $api_token; // Cloudflare API 令牌
    private $zone_id;   // 区域 ID (Zone ID)

    /**
     * 构造函数：初始化 API 凭证
     */
    public function __construct($api_token, $zone_id) {
        $this->api_token = $api_token;
        $this->zone_id = $zone_id;
    }

    /**
     * 执行清理请求
     * @param array $urls 需要清理的 URL 数组
     * @param bool $purge_all 是否清理整个站点的缓存
     * @param bool $fire_and_forget 是否开启“闪电模式”（不等待返回结果，直接继续）
     * @return array|bool 返回处理结果或布尔值
     */
    public function execute($urls = [], $purge_all = false, $fire_and_forget = false) {
        // 如果没有配置核心参数，直接终止
        if (empty($this->api_token) || empty($this->zone_id)) return false;

        // 构建请求体：要么清理全部，要么清理特定文件列表
        $body = $purge_all ? ['purge_everything' => true] : ['files' => array_values($urls)];
        
        // 如果是闪电模式，设置极短超时，不阻塞 PHP 进程
        $timeout = $fire_and_forget ? 0.01 : 15;

        $response = wp_remote_post("https://api.cloudflare.com/client/v4/zones/{$this->zone_id}/purge_cache", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => json_encode($body),
            'method'  => 'POST',
            'timeout' => $timeout,
            'blocking' => !$fire_and_forget, // 闪电模式下非阻塞
        ]);

        // 闪电模式直接返回伪成功状态
        if ($fire_and_forget) {
            return ['success' => true, 'error' => '', 'urls' => $urls, 'raw' => 'Fire & Forget Mode Active'];
        }

        return $this->parse_response($response, $urls, $purge_all);
    }

    /**
     * 解析 API 返回的结果
     */
    private function parse_response($response, $urls, $purge_all) {
        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message(), 'urls' => $urls, 'raw' => 'WP_Error'];
        }
        
        $code = wp_remote_retrieve_response_code($response);
        $res_body = wp_remote_retrieve_body($response);
        $data = json_decode($res_body, true);
        
        // 只有 HTTP 200 且 JSON 中的 success 为 true 才算成功
        $success = ($code === 200 && isset($data['success']) && $data['success'] === true);

        return [
            'success' => $success,
            'error'   => !$success ? ($data['errors'][0]['message'] ?? 'HTTP ' . $code) : '',
            'urls'    => $purge_all ? ['全站清理'] : $urls,
            'raw'     => $res_body 
        ];
    }
}

/**
 * 类名：CF_URL_Generator
 * 功能：根据 WordPress 的动作生成受影响的 URL 列表
 */
class CF_URL_Generator {
    /**
     * 获取受影响的 URL（文章页、首页、分类页、标签页等）
     * @param int $post_id 文章 ID
     * @param bool $include_archive 是否包含存档页（首页/分类等）
     */
    public static function get_affected_urls($post_id, $include_archive = true) {
        if (!$post_id) return [];
        
        $urls = [get_permalink($post_id)]; // 首先加入文章本身 URL
        $max_pages = intval(get_option('cf_purge_pages', 0)); // 获取设置的清理深度

        if ($include_archive) {
            // 1. 处理首页及其分页
            $urls[] = home_url('/');
            for ($i = 2; $i <= ($max_pages + 1); $i++) {
                $urls[] = user_trailingslashit(home_url("/page/$i"));
            }
            
            // 2. 处理文章关联的分类、标签、自定义分类法
            $taxonomies = get_object_taxonomies(get_post_type($post_id));
            foreach ($taxonomies as $tax) {
                $terms = wp_get_object_terms($post_id, $tax);
                if (!is_wp_error($terms)) {
                    foreach ($terms as $term) {
                        $link = get_term_link($term);
                        if (is_wp_error($link)) continue;
                        
                        $urls[] = $link;
                        // 处理分类/标签页的前几页
                        for ($i = 2; $i <= ($max_pages + 1); $i++) {
                            $urls[] = user_trailingslashit(trailingslashit($link) . "page/$i");
                        }
                    }
                }
            }
        }
        // 去重并处理 URL 参数
        return self::apply_query_params(array_unique($urls));
    }

    /**
     * 为每个 URL 附加特定的查询参数（如为了清理特定的缓存 Key）
     */
    private static function apply_query_params($urls) {
        $params = array_filter(array_map('trim', explode("\n", get_option('cf_query_params', ''))));
        if (empty($params)) return array_values($urls);
        
        $final = [];
        foreach ($urls as $url) {
            $url = strtok($url, '#'); // 移除锚点
            $final[] = $url;
            foreach ($params as $p) {
                $p = ltrim($p, "?&");
                $sep = (strpos($url, '?') === false) ? '?' : '&';
                $final[] = $url . $sep . $p;
            }
        }
        return array_unique($final);
    }
}

/**
 * 类名：CF_Smart_Purge
 * 功能：核心控制类，负责 Hook 挂载、逻辑分发和后台管理
 */
class CF_Smart_Purge {
    private static $instance = null;
    private $service;

    /**
     * 单例模式获取实例
     */
    public static function get_instance() {
        if (self::$instance == null) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        // 初始化 API 服务
        $this->service = new CF_Purge_Service(get_option('cf_api_token'), get_option('cf_zone_id'));
        $this->init_hooks();
    }

    /**
     * 注册 WordPress 钩子
     */
    private function init_hooks() {
        // 插件列表快捷设置链接
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'plugin_action_links']);
        // 菜单项
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_bar_menu', [$this, 'add_toolbar_node'], 999);
        
        // 核心：文章状态变更（发布、更新、由草稿转发布等）
        add_action('transition_post_status', [$this, 'handle_post_status'], 10, 3);
        
        // 核心：处理删除动作（在数据库关系被彻底删除前执行）
        add_action('wp_trash_post', [$this, 'handle_delete_purge']);    // 移至回收站
        add_action('before_delete_post', [$this, 'handle_delete_purge']); // 永久删除
        
        // 核心：评论状态变更及新评论
        add_action('transition_comment_status', [$this, 'handle_comment_status_transition'], 10, 3);
        add_action('comment_post', [$this, 'handle_new_comment_direct'], 20, 2);
        
        // 显示清理结果通知
        add_action('admin_notices', [$this, 'display_notices']);
    }

    /**
     * 逻辑：发布或更新文章
     */
    public function handle_post_status($new, $old, $post) {
        // 只有当前状态或新状态涉及 'publish'（发布）时，才有必要清理缓存
        if ($new === 'publish') {
            $this->do_purge_action(CF_URL_Generator::get_affected_urls($post->ID, true), false, true);
        }
    }

    /**
     * 逻辑：删除文章
     * 注意：在文章被删除前获取其关联的分类等 URL，否则删除后无法获取对应关系
     */
    public function handle_delete_purge($post_id) {
        $post = get_post($post_id);
        // 只对原本已发布的文章执行清理
        if (!$post || $post->post_status !== 'publish') return;
    
        $urls = CF_URL_Generator::get_affected_urls($post_id, true);
        if (!empty($urls)) {
            $this->do_purge_action($urls, false, true);
        }
    }

    /**
     * 评论状态变更处理（如：从待审变为批准）
     */
    public function handle_comment_status_transition($new, $old, $comment) {
        if ($new === 'approved' || $old === 'approved') {
            // 评论变动只清理该文章页，不清理首页/存档（根据需求可自行调整）
            $this->do_purge_action(CF_URL_Generator::get_affected_urls($comment->comment_post_ID, false), false, false);
        }
    }

    /**
     * 直接发布新评论（无需审核的情况）
     */
    public function handle_new_comment_direct($id, $approved) {
        if ($approved === 1) {
            $comment = get_comment($id);
            if ($comment) $this->do_purge_action(CF_URL_Generator::get_affected_urls($comment->comment_post_ID, false), false, false);
        }
    }

    /**
     * 核心动作：执行清理并处理并发锁
     * @param array $urls URL 列表
     * @param bool $purge_all 全站清理开关
     * @param bool $enable_log 是否记录日志用于后台显示
     */
    public function do_purge_action($urls, $purge_all, $enable_log = true) {
        if (!$purge_all && empty($urls)) return;
        
        // 1. URL 预处理：去重并排序，确保生成的锁 Key 是唯一的
        if (!$purge_all) {
            $urls = array_unique($urls);
            sort($urls);
        }

        $ff = get_option('cf_fire_forget', '0') === '1';
        
        // 2. 防抖锁机制：防止在短时间内对同一组 URL 重复发起清理请求
        $lock_key = 'cf_lck_' . md5(serialize($urls) . $purge_all);
        if (get_transient($lock_key)) return;
        set_transient($lock_key, true, 5); // 设置 5 秒锁

        // 3. 分批处理：Cloudflare API 限制单次最多 30 个 URL
        $chunks = $purge_all ? [[]] : array_chunk($urls, 30);
        $results = [];
        foreach ($chunks as $chunk) {
            $results[] = $this->service->execute($chunk, $purge_all, $ff);
        }

        // 4. 日志存储：用于在后台页面上方弹出成功/失败提示
        if ($enable_log && get_option('cf_debug_mode') === '1' && !$ff) {
            set_transient('cf_purge_log', $results, 300);
        }
    }

    /**
     * 设置页面快捷链接
     */
    public function plugin_action_links($links) {
        $settings_link = sprintf('<a href="%s">%s</a>', admin_url('options-general.php?page=cf-purge-settings'), __('Settings'));
        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * 注册后台管理菜单
     */
    public function add_menu() {
        add_options_page('Cloudflare Purge Settings', 'Cloudflare缓存', 'edit_posts', 'cf-purge-settings', [$this, 'render_page']);
    }

    /**
     * 顶部工具栏快捷入口
     */
    public function add_toolbar_node($wp_admin_bar) {
        if (current_user_can('edit_posts')) {
            $wp_admin_bar->add_node(['id' => 'cf_purge', 'title' => 'CF缓存清理', 'href' => admin_url('options-general.php?page=cf-purge-settings')]);
        }
    }

    /**
     * 渲染后台设置页面
     */
    public function render_page() {
        // 保存配置逻辑
        if (isset($_POST['cf_save'])) {
            check_admin_referer('cf_purge_action', 'cf_nonce');
            update_option('cf_api_token', trim(sanitize_text_field($_POST['cf_api_token'])));
            update_option('cf_zone_id', trim(sanitize_text_field($_POST['cf_zone_id'])));
            update_option('cf_debug_mode', isset($_POST['cf_debug_mode']) ? '1' : '0');
            update_option('cf_fire_forget', isset($_POST['cf_fire_forget']) ? '1' : '0');
            update_option('cf_purge_pages', intval($_POST['cf_purge_pages']));
            update_option('cf_query_params', sanitize_textarea_field($_POST['cf_query_params']));
            echo '<div class="updated"><p>设置已保存。</p></div>';
        }
        
        // 手动清理 URL 逻辑
        if (isset($_POST['cf_manual_action'])) {
            check_admin_referer('cf_purge_action', 'cf_nonce');
            $urls = array_filter(array_map('trim', explode("\n", $_POST['cf_manual_urls'])));
            if (!empty($urls)) $this->do_purge_action($urls, false, true);
        }
        
        // 手动全站清理逻辑
        if (isset($_POST['cf_purge_all_action'])) {
            check_admin_referer('cf_purge_action', 'cf_nonce');
            $this->do_purge_action([], true, true);
        }

        ?>
        <div class="wrap">
            <h1>Cloudflare 缓存管理</h1>
            <form method="post" style="margin-top:20px;">
                <?php wp_nonce_field('cf_purge_action', 'cf_nonce'); ?>
                <div style="display: flex; gap: 20px; flex-wrap: wrap;">
                    <div style="flex: 2; min-width: 400px;">
                        <table class="form-table">
                            <tr>
                                <th>API Token</th>
                                <td>
                                    <input type="password" name="cf_api_token" value="<?php echo esc_attr(get_option('cf_api_token')); ?>" class="regular-text">
                                    <div style="margin-top: 10px; padding: 12px; background: #f0f6fb; border-left: 4px solid #11a0d2; max-width: 600px;">
                                        <strong>如何获取自定义令牌：</strong><br>
                                        1. 访问 <a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank">Cloudflare API 令牌页面</a>。<br>
                                        2. 找到 <strong>“自定义令牌”</strong> 部分，点击 <strong>“创建自定义令牌”</strong>。<br>
                                        3. <strong>权限设置：</strong> 选择 <code>区域 (Zone)</code> | <code>清除缓存 (Cache Purge)</code> | <code>清除 (Purge)</code>。<br>
                                        4. <strong>详细资源：</strong> 选择 <code>包括 (Include)</code> | <code>所有区域 (All zones)</code> (或选特定域名)。<br>
                                        5. 点击继续并生成令牌。
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <th>Zone ID</th>
                                <td>
                                    <input type="text" name="cf_zone_id" value="<?php echo esc_attr(get_option('cf_zone_id')); ?>" class="regular-text">
                                    <p class="description">前往 <a href="https://dash.cloudflare.com/" target="_blank">Cloudflare 控制台</a> -> 点击您的域名 -> 在右侧栏 <strong>“概述 (Overview)”</strong> 页面下方即可找到 <strong>区域 ID（Zone ID）</strong>。</p>
                                </td>
                            </tr>
                            <tr>
                                <th>清理分页深度</th>
                                <td>
                                    <input type="number" name="cf_purge_pages" value="<?php echo esc_attr(get_option('cf_purge_pages', 0)); ?>">
                                    <p class="description">除了第一页，额外清理多少页存档页（0 为仅首页/第一页）。</p>
                                </td>
                            </tr>
                            <tr>
                                <th>附加 URL 参数</th>
                                <td>
                                    <textarea name="cf_query_params" rows="3" class="large-text" placeholder="例如：lang=en"><?php echo esc_textarea(get_option('cf_query_params')); ?></textarea>
                                    <p class="description">
                                        如果你的缓存按参数区分（如 WebP 插件），请每行输入一个参数。<br>
                                        <b>填写格式：</b>直接填 <code>lang=en</code> 即可（开头带不带 <code>?</code> 或 <code>&</code> 均可，系统会自动识别）。
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th>极致性能</th>
                                <td>
                                    <label><input type="checkbox" id="cf_fire_forget" name="cf_fire_forget" value="1" <?php checked(get_option('cf_fire_forget', '0'), '1'); ?>> <b>开启闪电模式</b></label>
                                    <p class="description">物理极限速度：PHP 不等待 API 返回结果即继续，不记录任何日志。</p>
                                </td>
                            </tr>
                            <tr>
                                <th>日志调试</th>
                                <td>
                                    <label><input type="checkbox" id="cf_debug_mode" name="cf_debug_mode" value="1" <?php checked(get_option('cf_debug_mode'), '1'); ?>> 开启详细反馈</label>
                                    <p class="description">开启后显示清理结果及 API 原文（仅在非闪电模式有效）。</p>
                                </td>
                            </tr>
                        </table>
                        <input type="submit" name="cf_save" class="button button-primary" value="保存配置">
                    </div>
                    <div style="flex: 1; min-width: 280px; background: #fff; padding: 15px; border: 1px solid #ccd0d4; border-radius: 4px;">
                        <h3>手动操作</h3>
                        <textarea name="cf_manual_urls" rows="5" style="width:100%;" placeholder="每行一个完整的 URL..."></textarea>
                        <input type="submit" name="cf_manual_action" class="button" style="width:100%; margin:10px 0;" value="清理指定 URL">
                        <hr>
                        <input type="submit" name="cf_purge_all_action" class="button button-link-delete" style="color:#d63638; width:100%; border:1px solid #d63638;" value="清理全站缓存" onclick="return confirm('确认清理全站？')">
                    </div>
                </div>
            </form>
            <script>
                // 简单的 UI 交互逻辑：闪电模式与调试模式互斥
                document.addEventListener('DOMContentLoaded', function() {
                    const ff = document.getElementById('cf_fire_forget');
                    const debug = document.getElementById('cf_debug_mode');
                    function sync() {
                        if (ff.checked) {
                            debug.checked = false;
                            debug.disabled = true;
                            debug.parentElement.style.opacity = '0.5';
                        } else {
                            debug.disabled = false;
                            debug.parentElement.style.opacity = '1';
                        }
                    }
                    ff.addEventListener('change', sync);
                    sync();
                });
            </script>
        </div>
        <?php
    }

    /**
     * 渲染后台通知
     */
    public function display_notices() {
        if (get_option('cf_fire_forget') === '1') return; 
        
        $logs = get_transient('cf_purge_log');
        if (!$logs) return;
        delete_transient('cf_purge_log'); // 阅后即焚

        foreach ($logs as $log) {
            $class = $log['success'] ? 'notice-success' : 'notice-error';
            $title = $log['success'] ? 'Cloudflare 清理成功' : 'Cloudflare 清理失败: ' . esc_html($log['error']);
            
            echo "<div class='notice $class is-dismissible' style='padding:10px;'>";
            echo "<p style='margin:5px 0;'><strong>$title</strong></p>";
            
            // 展示清理的 URL 列表
            if (!empty($log['urls'])) {
                echo "<div style='font-weight:bold; font-size:12px; margin-top:10px;'>处理的 URL:</div>";
                echo "<ul style='margin:5px 0; max-height:100px; overflow-y:auto; background:rgba(0,0,0,0.03); padding:8px; border-radius:4px; border:1px solid #ddd;'>";
                foreach ($log['urls'] as $url) {
                    echo "<li style='font-size:11px; font-family:monospace; line-height:1.4;'>" . esc_url($url) . "</li>";
                }
                echo "</ul>";
            }

            // 调试模式下展示 API 返回的原始 JSON
            if (!empty($log['raw']) && get_option('cf_debug_mode') === '1') {
                echo "<div style='font-weight:bold; font-size:12px; margin-top:10px;'>API 响应详情:</div>";
                echo "<pre style='margin:5px 0; background:#222; color:#0f0; padding:10px; border-radius:4px; font-size:11px; overflow-x:auto;'>" . esc_html($log['raw']) . "</pre>";
            }
            echo "</div>";
        }
    }
}

// 初始化插件
CF_Smart_Purge::get_instance();
