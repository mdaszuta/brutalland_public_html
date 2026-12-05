<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch\service;

use phpbb\auth\auth;
use phpbb\config\config;
use phpbb\user;

class search_helper
{
	public const MIN_QUERY_LENGTH = 2;
	public const MAX_QUERY_LENGTH = 100;

	protected $auth;
	protected $config;
	protected $user;

	/** @var array<string, string>|null */
	private $normalization_map = null;

	public function __construct(auth $auth, config $config, user $user)
	{
		$this->auth   = $auth;
		$this->config = $config;
		$this->user   = $user;
	}

	/**
	 * Check whether live topic search is enabled for the current visitor.
	 */
	public function is_enabled(): bool
	{
		return !empty($this->config['load_search'])
			&& $this->auth->acl_get('u_search')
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
	 * This map is used to ensure that both PHP and SQL use the same normalization rules
	 * for case-insensitive and special character-insensitive comparisons.
	 * The map is loaded from a configuration file.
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
}