<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use phpbb\template\template;
use phpbb\controller\helper as controller_helper;
use phpbb\path_helper;
use phpbb\language\language;
use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\user;

class main_listener implements EventSubscriberInterface
{
    protected $template;
    protected $controller_helper;
    protected $path_helper;
    protected $language;
    protected $auth;
    protected $config;
    protected $user;

    public function __construct(
        template $template,
        controller_helper $controller_helper,
        path_helper $path_helper,
        language $language,
        auth $auth,
        config $config,
        user $user
    )
    {
        $this->template          = $template;
        $this->controller_helper = $controller_helper;
        $this->path_helper       = $path_helper;
        $this->language          = $language;
        $this->auth              = $auth;
        $this->config            = $config;
        $this->user              = $user;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // This event happens on every page load, so we can use it to conditionally add our assets and config
            'core.page_header' => 'add_topicsearch_assets',
        ];
    }

    public function add_topicsearch_assets(): void
    {
        $enabled = !empty($this->config['load_search'])
            && $this->auth->acl_get('u_search')
            && empty($this->user->data['is_bot']);

        if (!$enabled)
        {
            return;
        }

        static $normalization_map = null;
        if ($normalization_map === null)
        {
            $normalization_map = require __DIR__ . '/../config/normalization_map.php';
        }

        // Third param false ensures raw '&' instead of '&amp;' for JS fetch()
        $ajax_url = $this->controller_helper->route('mdaszuta_topicsearch_ajax', [], false);
        // Web-relative root path works reliably on nested routes like /help/faq or /app.php/...
        $root_path = $this->path_helper->get_web_root_path();

        $topicsearch_config = [
            'ajaxUrl'          => $ajax_url,
            'rootPath'         => $root_path,
            'normalizationMap' => $normalization_map,
            'viewTopic'        => $this->language->lang('VIEW_TOPIC'),
            'viewNewestPost'   => $this->language->lang('VIEW_NEWEST_POST'),
            'jumpTo'           => $this->language->lang('JUMP_TO'),
            'forumSmall'       => $this->language->lang('FORUM_SMALL'),
            'goToLastPost'     => $this->language->lang('GOTO_LAST_POST'),
        ];

        $json_flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;

        $this->template->assign_vars([
            'S_TOPICSEARCH_ENABLED' => true,
            'TOPICSEARCH_CONFIG'    => json_encode($topicsearch_config, $json_flags) ?: '{}',
        ]);
    }
}
