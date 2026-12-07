<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch\service;

use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\language\language;
use phpbb\user;

final class search_helper
{
    public const MIN_QUERY_LENGTH = 2;
    public const MAX_QUERY_LENGTH = 100;

    /** @var array<string, string>|null */
    private ?array $normalization_map = null;

    private bool $ext_lang_loaded = false;

    public function __construct(
        private auth $auth,
        private config $config,
        private user $user,
        private language $language,
    ) {
    }

    /**
     * Check whether live topic search is enabled for the current visitor.
     */
    public function is_enabled(): bool
    {
        return !empty($this->config['load_search'])
            && $this->auth->acl_get('u_search')
            && $this->auth->acl_getf_global('f_search')
            && $this->auth->acl_getf_global('f_read')
            && empty($this->user->data['is_bot']);
    }

    /**
     * Validate decoded query character length against configured bounds.
     */
    public function is_valid_query_length(int $length): bool
    {
        return $length >= self::MIN_QUERY_LENGTH && $length <= self::MAX_QUERY_LENGTH;
    }

    /**
     * Lazily load and return the normalization map for special character replacements.
     * This map is used to ensure that PHP, SQL, and JS use the same normalization rules
     * for case-insensitive and special character-insensitive comparisons.
     *
     * @return array<string, string> The normalization map
     */
    public function get_normalization_map(): array
    {
        if ($this->normalization_map === null)
        {
            $this->normalization_map = require __DIR__ . '/../config/normalization_map.php';
        }

        return $this->normalization_map;
    }

    /**
     * Return UI language labels needed by the frontend script (from core phpBB language packs).
     *
     * @return array<string, string>
     */
    public function get_frontend_labels(): array
    {
        return [
            'viewTopic'      => $this->language->lang('VIEW_TOPIC'),
            'viewNewestPost' => $this->language->lang('VIEW_NEWEST_POST'),
            'jumpTo'         => $this->language->lang('JUMP_TO'),
            'forumSmall'     => $this->language->lang('FORUM_SMALL'),
            'goToLastPost'   => $this->language->lang('GOTO_LAST_POST'),
        ];
    }

    /**
     * Format localized ARIA status announcement using phpBB's native PLURAL_RULE.
     */
    public function format_status_message(int $count, string $top_title = ''): string
    {
        $this->load_extension_lang();

        if ($count <= 0)
        {
            return $this->language->lang('TOPICSEARCH_STATUS', 0);
        }

        return $this->language->lang('TOPICSEARCH_STATUS', $count, $top_title);
    }

    /**
     * Lazily load the extension's language file once per request.
     */
    private function load_extension_lang(): void
    {
        if (!$this->ext_lang_loaded)
        {
            $this->language->add_lang('common', 'mdaszuta/topicsearch');
            $this->ext_lang_loaded = true;
        }
    }
}
