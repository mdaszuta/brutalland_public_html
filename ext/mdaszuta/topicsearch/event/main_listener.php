<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use phpbb\template\template;
use phpbb\controller\helper as controller_helper;
use phpbb\path_helper;
use phpbb\language\language;
use mdaszuta\topicsearch\service\search_helper;

final class main_listener implements EventSubscriberInterface
{
    public function __construct(
        private template $template,
        private controller_helper $controller_helper,
        private path_helper $path_helper,
        private language $language,
        private search_helper $search_helper,
    ) {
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
        if (!$this->search_helper->is_enabled())
        {
            return;
        }

        $this->language->add_lang('common', 'mdaszuta/topicsearch');
        // Third param false ensures raw '&' instead of '&amp;' for JS fetch()
        $ajax_url = $this->controller_helper->route('mdaszuta_topicsearch_ajax', [], false);
        // Web-relative root path works reliably on nested routes like /help/faq or /app.php/...
        $root_path = $this->path_helper->get_web_root_path();

        $topicsearch_config = [
            'ajaxUrl'          => $ajax_url,
            'rootPath'         => $root_path,
            'minQueryLength'   => search_helper::MIN_QUERY_LENGTH,
            'maxQueryLength'   => search_helper::MAX_QUERY_LENGTH,
            'normalizationMap' => $this->search_helper->get_normalization_map(),
            'viewTopic'        => $this->language->lang('VIEW_TOPIC'),
            'viewNewestPost'   => $this->language->lang('VIEW_NEWEST_POST'),
            'jumpTo'           => $this->language->lang('JUMP_TO'),
            'forumSmall'       => $this->language->lang('FORUM_SMALL'),
            'goToLastPost'     => $this->language->lang('GOTO_LAST_POST'),
            'statusNone'       => $this->language->lang('TOPICSEARCH_STATUS_NONE'),
            'statusOne'        => $this->language->lang('TOPICSEARCH_STATUS_ONE'),
            'statusFew'        => $this->language->lang('TOPICSEARCH_STATUS_FEW'),
            'statusMany'       => $this->language->lang('TOPICSEARCH_STATUS_MANY'),
        ];

        $json_flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;

        $this->template->assign_vars([
            'S_TOPICSEARCH_ENABLED' => true,
            'TOPICSEARCH_CONFIG'    => json_encode($topicsearch_config, $json_flags) ?: '{}',
        ]);
    }
}
