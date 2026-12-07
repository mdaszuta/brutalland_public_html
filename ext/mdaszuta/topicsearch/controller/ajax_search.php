<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch\controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use phpbb\request\request_interface;
use phpbb\db\driver\driver_interface;
use phpbb\user;
use phpbb\auth\auth;
use phpbb\content_visibility;
use mdaszuta\topicsearch\service\search_helper;

final class ajax_search
{
	// Storage HTML entities written by phpBB's htmlspecialchars(..., ENT_COMPAT) in topic_title.
	private const HTML_ENTITIES = [
		'&quot;' => '"',
		'&lt;'   => '<',
		'&gt;'   => '>',
		'&amp;'  => '&', // IMPORTANT: '&amp;' MUST remain last so double-encoded literals like '&amp;quot;' decode to '&quot;', not '"'.
	];

	private const MAX_RESULTS = 20;

	private const RATE_WINDOW = 60; // 60 seconds
	private const RATE_LIMIT_USER = 90; // 90 requests per minute for logged-in users
	private const RATE_LIMIT_GUEST = 60; // 60 requests per minute for guests

	private const SEARCH_CACHE_TTL = 120; // 120 seconds for server cached search results
	private const SEARCH_CACHE_MAX_LEN = 10; // Max query length eligible for guest APCu cache, queries for logged-in users are not stored in shared cache to avoid stale unread tracking data

	/**
	 * Constructor for the ajax_search class.
	 * Initializes the database driver, request handler, user object, auth system, content visibility handler, and search helper.
	 * @param driver_interface $db Database driver instance
	 * @param request_interface $request Request handler instance
	 * @param user $user User object
	 * @param auth $auth Authentication system
	 * @param content_visibility $content_visibility Content visibility service for handling topic visibility based on user permissions
	 * @param search_helper $search_helper Shared topic search helper (availability, query bounds, normalization map, language)
	 */
	public function __construct(
		private driver_interface $db,
		private request_interface $request,
		private user $user,
		private auth $auth,
		private content_visibility $content_visibility,
		private search_helper $search_helper,
	) {
	}

	/**
	 * Return true when the string contains only ASCII bytes (0x00-0x7F).
	 * This is used to determine if the string can be normalized using simple lowercase conversion
	 * or if it requires special character normalization.
	 * Also helps to avoid unnecessary REPLACE() calls in SQL for ASCII-only search strings.
	 * @param string $str The input string
	 * @return bool True if the string is ASCII (empty string is considered ASCII), false otherwise
	 */
	private static function is_ascii(string $str): bool
	{
		return mb_check_encoding($str, 'ASCII');
	}

	/**
	 * Fold accented Unicode characters to their ASCII base letters (via NFD + stripping combining marks)
	 * solely for safe SQL REPLACE() pruning. Returns the original string unchanged if already ASCII or ext-intl is unavailable.
	 * @param string $str Already-normalized search string
	 * @return string ASCII-folded probe string (may still be non-ASCII for non-Latin scripts or when ext-intl is absent)
	 */
	private static function fold_to_ascii_probe(string $str): string
	{
		if (self::is_ascii($str) || !class_exists(\Normalizer::class)) {
			return $str;
		}

		$decomposed = \Normalizer::normalize($str, \Normalizer::FORM_D);
		if (!is_string($decomposed)) {
			return $str;
		}

		return preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $str;
	}

	/**
	 * Normalize the search string for case-insensitive and special character-insensitive comparison.
	 * This function converts the string to lowercase and replaces special characters
	 * according to the normalization map defined in config/normalization_map.php.
	 * It ensures that both PHP and SQL use the same normalization rules.
	 * Ensures conversion of 4-byte UTF-8 characters to NCR (Numeric Character Reference), by using utf8_encode_ucr.
	 * @param string $str The input search string
	 * @return string The normalized search string
	 */
	private function normalize_search_string(string $str): string
	{
		if (self::is_ascii($str)) {
			return strtolower($str); // ASCII -> just lowercase
		}
		return utf8_encode_ucr(strtr(utf8_strtolower($str), $this->search_helper->get_normalization_map()));
	}

	/**
	 * Check whether a SQL REPLACE() targeting $replacement can possibly affect matching $search_probe.
	 * @param string $search_probe  ASCII-folded normalized search probe (before SQL/LIKE escaping)
	 * @param string $replacement   ASCII replacement value from normalization_map.php or HTML_ENTITIES map key
	 * @return bool True if applying this REPLACE() call can affect the match result
	 */
	private static function replacement_can_match(string $search_probe, string $replacement): bool
	{
		$replacement_length = strlen($replacement);
		if ($replacement_length === 1) {
			return str_contains($search_probe, $replacement);
		}

		if (str_contains($search_probe, $replacement)) {
			return true;
		}

		// Handle case where $search_probe is shorter than $replacement (future-proofing for 3+ char mappings)
		if ($replacement_length > strlen($search_probe) && str_contains($replacement, $search_probe)) {
			return true;
		}

		// Boundary overlaps: $search_probe ends with a prefix of $replacement, or starts with a suffix of $replacement
		for ($i = 1; $i < $replacement_length; $i++) {
			if (str_ends_with($search_probe, substr($replacement, 0, $i)) || str_starts_with($search_probe, substr($replacement, $i))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a pruned SQL expression that normalizes the topic title.
	 * Only includes REPLACE() calls that can mathematically affect matching $normalized_search.
	 * For accented Latin queries (e.g. Polish), folds diacritics to an ASCII probe (via ext-intl Normalizer)
	 * solely for pruning decisions while preserving safety against accent-insensitive collation collisions (e.g. 'ót' -> 'ot' vs '&quot;').
	 * @param string $column_title      SQL column expression (e.g. 't.topic_title')
	 * @param string $normalized_search Already-normalized search string (before SQL/LIKE escaping)
	 * @return string The SQL expression for normalized title comparison
	 */
	private function build_normalized_title_sql(string $column_title, string $normalized_search): string
	{
		$map = $this->search_helper->get_normalization_map();
		$sql = "LOWER($column_title)";
		$pruning_probe = self::fold_to_ascii_probe($normalized_search);
		$prune = ($pruning_probe !== '' && self::is_ascii($pruning_probe));

		/** Decode phpBB storage HTML entities before character normalization:
		 *  When $pruning_probe is ASCII, prune entities that can neither create a match for the decoded char
		 *  nor cause a false-positive match against the encoded entity (e.g. 'am' -> '&amp;', 'qu' -> '&quot;', 'ót' -> 'ot' -> '&quot;').
		 *  Otherwise (e.g. non-Latin scripts or ext-intl unavailable), apply all entities defensively.
		 */
		foreach (self::HTML_ENTITIES as $entity => $char) {
			if ($prune && !str_contains($pruning_probe, $char) && !self::replacement_can_match($pruning_probe, $entity)) { continue; }

			$entity_escaped = $this->db->sql_escape($entity);
			$char_escaped = $this->db->sql_escape($char);
			$sql = "REPLACE($sql, '$entity_escaped', '$char_escaped')";
		}

		// Apply custom non-ASCII -> lowercase ASCII normalization map.
		foreach ($map as $map_from => $map_to) {
			if ($prune && !self::replacement_can_match($pruning_probe, $map_to)) { continue; }

			$map_from_escaped = $this->db->sql_escape($map_from);
			$map_to_escaped = $this->db->sql_escape($map_to);
			$sql = "REPLACE($sql, '$map_from_escaped', '$map_to_escaped')";
		}

		return $sql;
	}

	/**
	 * Get the list of allowed forums for the current user.
	 * It retrieves the allowed forums based on the user's read and search permissions, and excludes any password-protected forums.
	 * @return array<int> List of forum IDs that the user can read and search
	 */
	private function get_allowed_forums(): array
	{
		$allowed = array_intersect_key(
			$this->auth->acl_getf('f_read', true),
			$this->auth->acl_getf('f_search', true)
		);

		if (empty($allowed)) { return []; }

		$passworded = $this->user->get_passworded_forums();
		if (!empty($passworded)) {
			$allowed = array_diff_key($allowed, array_flip($passworded));
		}

		return array_map('intval', array_keys($allowed));
	}

	/**
	 * Create a hardened JSON response with nosniff and private no-store cache headers.
	 * @param array $data Response payload
	 * @param int $status HTTP status code
	 * @return JsonResponse
	 */
	private function create_json_response(array $data, int $status = 200): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');

		return $response;
	}

	/**
	 * Lightweight APCu sliding-window rate limiter (fail-open if APCu is unavailable).
	 * Protects MySQL from full-table-scan floods without impacting normal typing responsiveness.
	 * Logged-in users are tracked by user_id, guests by IP address.
	 * @param bool $is_guest True if the current user is a guest, false if logged-in
	 * @return bool True if the user has exceeded the allowed number of requests per interval, false otherwise
	 */
	private function is_rate_limited(bool $is_guest): bool
	{
		if (!function_exists('apcu_enabled') || !apcu_enabled()) {
			return false;
		}

		// Determine rate limit and APCu bucket
		$limit = $is_guest ? self::RATE_LIMIT_GUEST : self::RATE_LIMIT_USER;
		$bucket = $is_guest
			? 'g:' . ($this->user->ip ?: 'unknown')
			: 'u:' . (int) $this->user->data['user_id'];

		$key = 'mdaszuta_topicsearch:rate:' . $bucket;
		$now = intdiv(hrtime(true), 1000); // Current time in microseconds
		$window_start = $now - (self::RATE_WINDOW * 1_000_000);

		// Fetch the current request timestamps from APCu; if not found, initialize an empty array
		$requests = apcu_fetch($key, $success);
		if (!$success || !is_array($requests)) {
			$requests = [];
		}

		// Filter out timestamps that are outside the current rate limit window
		$requests = array_values(array_filter($requests, fn($t) => is_int($t) && $t > $window_start));
		if (count($requests) >= $limit) {
			return true;
		}

		// Add the current timestamp to the list and store it back in APCu with the window duration
		$requests[] = $now;
		apcu_store($key, $requests, self::RATE_WINDOW);

		return false;
	}

	/**
	 * Build a standardized search JSON response containing matched topics and an optional localized ARIA status.
	 *
	 * @param array $topics Formatted topic items
	 * @param bool $include_aria_status Whether to generate a localized status message (skip for invalid-length queries)
	 * @return JsonResponse
	 */
	private function create_search_response(array $topics = [], bool $include_aria_status = true): JsonResponse
	{
		$status = '';
		if ($include_aria_status) {
			$count = count($topics);
			$status = $count > 0
				? $this->search_helper->format_status_message($count, (string) ($topics[0]['title'] ?? ''))
				: $this->search_helper->format_status_message(0);
		}

		return $this->create_json_response([
			'topics' => $topics,
			'status' => $status,
		]);
	}

	/**
	 * Handle the AJAX search request.
	 * This method processes the search query, retrieves allowed forums,
	 * normalizes the search string, and fetches matching topics from the database.
	 * It returns a JSON response with the list of matching topics and localized status message with the number of results found.
	 * @return JsonResponse JSON response containing matched topics and localized status message
	 */
	public function handle(): JsonResponse
	{
		if (!$this->request->is_ajax()) {
			return $this->create_json_response(['error' => 'Invalid request'], 400);
		}

		// Check if search is enabled, user has permission, and not a bot
		if (!$this->search_helper->is_enabled()) {
			return $this->create_json_response(['error' => 'Search unavailable'], 403);
		}

		$is_guest = empty($this->user->data['is_registered']);

		// Rate limiting: check if the user has exceeded the allowed number of requests per minute
		if ($this->is_rate_limited($is_guest)) {
			return $this->create_json_response(['error' => 'Rate limit exceeded'], 429);
		}

		// Get the search query from the request and validate its decoded character length
		// Decode HTML entities added by request->variable() (ENT_COMPAT) so length validation and SQL matching operate on actual user characters
		$raw_query = (string) $this->request->variable('q', '', true);
		$query = trim(htmlspecialchars_decode($raw_query, ENT_COMPAT));
		$query_len = utf8_strlen($query);
		if (!$this->search_helper->is_valid_query_length($query_len)) {
			return $this->create_search_response([], false);
		}

		// Get list of allowed forums for current user
		$allowed_forums = $this->get_allowed_forums();
		if (empty($allowed_forums)) {
			return $this->create_search_response();
		}

		$normalized_search = $this->normalize_search_string($query);

		// Build complete forum + topic visibility SQL (handles approved, unapproved, soft-deleted, and reapprove states)
		$visibility_sql = $this->content_visibility->get_forums_visibility_sql('topic', $allowed_forums, 't.');

		// Cache search results in APCu for guests only (no unread tracking; keeps logged-in UX 100% live)
		$matched_topics = null;
		$use_cache = ($is_guest && self::SEARCH_CACHE_TTL > 0 && $query_len <= self::SEARCH_CACHE_MAX_LEN && function_exists('apcu_enabled') && apcu_enabled());
		$cache_key = '';

		if ($use_cache) {
			// Generate a cache key based on the normalized search string and visibility SQL then check if results are already cached
			$cache_key = 'mdaszuta_topicsearch:q:' . hash('sha256', $visibility_sql . '|' . $normalized_search);
			$cached = apcu_fetch($cache_key, $cache_hit);
			if ($cache_hit && is_array($cached)) {
				$matched_topics = $cached;
			}
		}

		// If no cached results for query, fetch from database and store in cache if applicable
		if ($matched_topics === null) {
			$matched_topics = $this->get_topics($normalized_search, $visibility_sql);

			if ($use_cache) {
				apcu_store($cache_key, $matched_topics, self::SEARCH_CACHE_TTL);
			}
		}

		// If no topics matched the search query, return an empty JSON response
		if (empty($matched_topics)) {
			return $this->create_search_response();
		}

		// Determine if we need to track unread topics for the current user (only for logged-in users)
		$track_topics = !$is_guest;
		$topics = [];
		$topic_tracking_info = [];

		if ($track_topics) {
			$forum_topics = [];

			// Group matched topics by forum ID for efficient tracking retrieval
			foreach ($matched_topics as $row) {
				$forum_id = (int) $row['forum_id'];
				$topic_id = (int) $row['topic_id'];
				$forum_topics[$forum_id][] = $topic_id;
			}

			// Retrieve the last read timestamps for the matched topics
			foreach ($forum_topics as $forum_id => $topic_ids) {
				$topic_tracking_info += get_complete_topic_tracking($forum_id, $topic_ids);
			}
		}

		// Build the response array with topic details and unread status
		foreach ($matched_topics as $row) {
			$topic_id = (int) $row['topic_id'];
			$forum_id = (int) $row['forum_id'];

			$unread = false;
			if ($track_topics) {
				$last_post_time = (int) $row['topic_last_post_time'];
				$last_read = isset($topic_tracking_info[$topic_id]) ? (int) $topic_tracking_info[$topic_id] : 0;
				$unread = ($last_post_time > $last_read);
			}

			$topics[] = [
				'id'					=> $topic_id,
				'title'					=> html_entity_decode($row['topic_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
				'topic_last_post_id'	=> (int) $row['topic_last_post_id'],
				'forum'					=> html_entity_decode($row['forum_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
				'forum_id'				=> $forum_id,
				'unread'				=> $unread,
			];
		}

		return $this->create_search_response($topics);
	}

	/**
	 * Retrieve topics matching the search query from the database.
	 * This method constructs and executes the SQL query to find topics
	 * that match the normalized search string, within allowed forums.
	 * It returns an array of topic rows with relevant information.
	 * @param string $normalized_search The normalized search string
	 * @param string $visibility_sql Complete SQL condition for allowed forums and topic visibility
	 * @return array Array of topic rows matching the search criteria
	 */
	private function get_topics(string $normalized_search, string $visibility_sql): array
	{
		$sql = $this->build_search_query($normalized_search, $visibility_sql);

		$result = $this->db->sql_query_limit($sql, self::MAX_RESULTS);
		$topic_rows = $this->db->sql_fetchrowset($result);
		$this->db->sql_freeresult($result);

		return is_array($topic_rows) ? $topic_rows : [];
	}

	/**
	 * Build the SQL query to search for topics matching the normalized search string.
	 * This method constructs a SQL query that searches for topics whose titles
	 * match the normalized search string, within the allowed forums.
	 * It uses LIKE patterns to find matches at the beginning or anywhere in the title.
	 * @param string $normalized_search The normalized search string
	 * @param string $visibility_sql Complete SQL condition for allowed forums and topic visibility
	 * @return string The SQL query string
	 */
	private function build_search_query(string $normalized_search, string $visibility_sql): string
	{
		// Escape user input for use in LIKE clause - neutralizes % and _ wildcards
		$escaped_search = $this->db->sql_escape(addcslashes($normalized_search, '\\%_'));

		// Prepare LIKE patterns
		$like_prefix = $escaped_search . '%';
		$like_anywhere = '%' . $escaped_search . '%';

		$normalized_expr = $this->build_normalized_title_sql('t.topic_title', $normalized_search);

		return "
			SELECT 
				sub.topic_id,
				sub.topic_title,
				sub.topic_last_post_id,
				sub.topic_last_post_time,
				sub.forum_id,
				sub.forum_name
			FROM (
				SELECT 
					t.topic_id, 
					t.topic_title, 
					t.topic_last_post_id, 
					t.topic_last_post_time, 
					f.forum_id, 
					f.forum_name,
					{$normalized_expr} AS normalized_title
				FROM " . TOPICS_TABLE . " t
				JOIN " . FORUMS_TABLE . " f ON t.forum_id = f.forum_id
				WHERE 
					t.topic_status <> " . ITEM_MOVED . "
					AND ({$visibility_sql})
			) sub
			WHERE sub.normalized_title LIKE '$like_anywhere'
			ORDER BY 
				CASE 
					WHEN sub.normalized_title LIKE '$like_prefix' THEN 1
					ELSE 2
				END,
				sub.topic_title ASC,
				sub.topic_id DESC
		";
	}

}
