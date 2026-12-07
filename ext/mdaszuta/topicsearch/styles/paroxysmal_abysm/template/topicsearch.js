(function(window, document) {
	"use strict";

	const DEBOUNCE_DELAY_MS = 150;
	const MAX_CACHE_ENTRIES = 50;

	const searchBox = document.getElementById('search-box-keywords');	// The search input element
	const resultBox = document.getElementById('autocomplete');			// The container where autocomplete results are displayed
	const statusBox = document.getElementById('autocomplete-status');	// The ARIA live region for announcing results to screen readers
	let activeIndex = -1;												// Tracks the currently highlighted result for keyboard navigation
	let activeItem = null;												// The currently highlighted result item (DOM element) for keyboard navigation

	if ( !searchBox || !resultBox ) return;

	// Set ARIA attributes for accessibility
	searchBox.setAttribute('role', 'combobox');
	searchBox.setAttribute('aria-controls', resultBox.id);
	searchBox.setAttribute('aria-autocomplete', 'list');
	searchBox.setAttribute('aria-expanded', 'false');

	let config = null;
	let normalizationMap = new Map();
	let configInitialized = false;

	/**
	 * Initialize and validate server-provided config (ajaxUrlPrefix, rootPath, query bounds, UI labels)
	 * and normalizationMap lazily on the first search (fail-closed if missing or invalid).
	 */
	function initConfigAndNormalization() {
		if ( configInitialized ) return; // Already initialized

		config = null;
		normalizationMap = new Map();

		try {
			const configScript = document.getElementById('topicsearch-config');
			if ( !configScript ) {
				console.warn('Topic search configuration script #topicsearch-config not found.');
			} else {
				const rawConfig = JSON.parse(configScript.textContent);
				if ( !rawConfig || typeof rawConfig !== 'object' ) {
					console.warn('Topic search configuration JSON must be an object.');
				} else {
					const hasValidAjaxUrl = (typeof rawConfig.ajaxUrl === 'string' && rawConfig.ajaxUrl.trim() !== '');
					const hasValidBounds = (
						Number.isInteger(rawConfig.minQueryLength) && rawConfig.minQueryLength > 0 &&
						Number.isInteger(rawConfig.maxQueryLength) && rawConfig.maxQueryLength >= rawConfig.minQueryLength
					);

					if ( hasValidAjaxUrl && hasValidBounds ) {
						const asString = (val) => (typeof val === 'string' ? val : '');
						const trimmedAjaxUrl = rawConfig.ajaxUrl.trim();

						config = {
							ajaxUrlPrefix: trimmedAjaxUrl + (trimmedAjaxUrl.includes('?') ? '&' : '?') + 'q=',
							rootPath: (typeof rawConfig.rootPath === 'string' && rawConfig.rootPath !== '') ? rawConfig.rootPath : './',
							minQueryLength: rawConfig.minQueryLength,
							maxQueryLength: rawConfig.maxQueryLength,
							viewTopic: asString(rawConfig.viewTopic),
							viewNewestPost: asString(rawConfig.viewNewestPost),
							jumpToForum: `${asString(rawConfig.jumpTo)} ${asString(rawConfig.forumSmall)}`.trim(),
							goToLastPost: asString(rawConfig.goToLastPost),
						};

						if ( rawConfig.normalizationMap && typeof rawConfig.normalizationMap === 'object' && !Array.isArray(rawConfig.normalizationMap) ) {
							normalizationMap = new Map(Object.entries(rawConfig.normalizationMap));
						}
					} else {
						console.warn('Topic search configuration is missing valid ajaxUrl or minQueryLength/maxQueryLength.');
					}
				}
			}
		} catch (e) {
			console.warn('Failed to parse topic search configuration and normalization map JSON:', e);
		}
		configInitialized = true;
	}

	/**
	 * Normalize a single character:
	 * - If it's a single ASCII character, return its lowercase version (fast path).
	 * - If it's a non-ASCII character, check the normalization map for a custom mapping (e.g., 'æ' -> 'ae').
	 * - If no custom mapping exists, use NFD normalization to split accents off base characters.
	 * - Remove all combining accent marks using a regex replace.
	 * - Convert the result to lowercase for case-insensitive matching.
	 * - Cache the normalized character for future lookups to improve performance.
	 */
	const charCache = new Map();

	function normalizeChar(ch) {
		if ( ch.length === 1 && ch.charCodeAt(0) < 128 ) {
			return ch.toLowerCase(); // ASCII fast path
		}
		if ( charCache.has(ch) ) { return charCache.get(ch); }

		const lowercaseCh = ch.toLowerCase();
		const mapped = normalizationMap.get(ch) ?? normalizationMap.get(lowercaseCh) ?? lowercaseCh;
		const normalized = mapped.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
		charCache.set(ch, normalized);

		return normalized;
	}

	/**
	 * Check if a string contains only ASCII characters.
	 */
	function isAscii(str) {
		return /^[\x00-\x7F]*$/.test(str);
	}

	/**
	 * Check whether query length (in Unicode code points, matching PHP's utf8_strlen) falls within the allowed search bounds.
	 */
	function isValidQueryLength(query) {
		initConfigAndNormalization();
		if ( !config ) {
			return false;
		}
		const length = Array.from(query).length;
		return length >= config.minQueryLength && length <= config.maxQueryLength;
	}

	/**
	 * Create a <mark> element safely using textContent (immune to XSS).
	 */
	function createHighlightMark(text, className) {
		const mark = document.createElement('mark');
		mark.className = className;
		mark.textContent = text;
		return mark;
	}

	/**
	 * Split query into Unicode code points, build its normalized string,
	 * and map each UTF-16 position in normalizedQuery back to the corresponding index in queryChars.
	 * Called once per query in renderResults() and passed to highlightMatch().
	 */
	function prepareNormalizedQuery(query) {
		const queryChars = Array.from(query);
		const normalizedQueryOffsetMap = [];
		let normalizedQuery = '';

		for (let i = 0; i < queryChars.length; i++) {
			const normalizedCharTmp = normalizeChar(queryChars[i]);
			normalizedQuery += normalizedCharTmp;
			for (let j = 0; j < normalizedCharTmp.length; j++) {
				normalizedQueryOffsetMap.push(i);
			}
		}

		return { queryChars, normalizedQuery, normalizedQueryOffsetMap };
	}

	/**
	 * Highlight query matches within a given text using fuzzy Unicode-aware matching.
	 * Accepts a precomputed normalizedQuery and normalizedQueryOffsetMap for efficiency.
	 * Returns a safe DocumentFragment (Text nodes + <mark> elements) to prevent XSS.
	 */
	function highlightMatch(text, query, queryChars, normalizedQuery, normalizedQueryOffsetMap) {
		const highlightedText = document.createDocumentFragment();

		if ( !text ) { return highlightedText; }
		// No query (or normalizes to empty string)? Return original text as a safe Text node to avoid infinite loop.
		if ( !query || !normalizedQuery ) {
			highlightedText.appendChild(document.createTextNode(text));
			return highlightedText;
		}

		if ( isAscii(text) && isAscii(query) ) {
			const lowercaseText = text.toLowerCase();
			const lowercaseQuery = query.toLowerCase();
			let start = 0;

			while (start < text.length) {
				const index = lowercaseText.indexOf(lowercaseQuery, start);
				if ( index === -1 ) {
					highlightedText.appendChild(document.createTextNode(text.slice(start))); // no more matches – append the rest untouched
					break;
				}

				if ( index > start ) {
					highlightedText.appendChild(document.createTextNode(text.slice(start, index))); // copy segment before the match
				}
				highlightedText.appendChild(createHighlightMark(text.slice(index, index + query.length), 'posthilit')); // wrap the matched segment
				start = index + query.length; // move past this match
			}
			return highlightedText;
		}

		const textChars = Array.from(text); // Split into full Unicode code points (safe for surrogate pairs)
		const normalizedChars = []; // Normalized string per original code point
		let normalizedText = '';

		for (let i = 0; i < textChars.length; i++) {
			const normalizedCharTmp = normalizeChar(textChars[i]);
			normalizedChars[i] = normalizedCharTmp;
			normalizedText += normalizedCharTmp;
		}

		// Identify match spans in normalizedText (safe: normalizedQuery.length > 0 checked above)
		const matchSpans = [];
		let position = 0;
		while ((position = normalizedText.indexOf(normalizedQuery, position)) !== -1) {
			matchSpans.push([position, position + normalizedQuery.length]); // Store match range
			position += normalizedQuery.length; // Move past this match
		}

		// If nothing matched, return the original text as a safe Text node
		if ( !matchSpans.length ) {
			highlightedText.appendChild(document.createTextNode(text));
			return highlightedText;
		}

		/**
		 * Iterate over the original text and group consecutive chars of the same highlight type.
		 * For each character in the original text, we check if it overlaps with any match spans.
		 * If it does, we determine if it's an exact match or a normalization match.
		 * We then wrap the matched characters in <mark> tags for highlighting.
		 * This allows us to handle both exact matches and normalization matches (e.g., 'æ' vs 'ae').
		 */
		let normalizedTextOffset = 0;
		let buffer = '';
		let currentType = null; // null, 'exact' or 'normalized'

		const flushBuffer = () => {
			if ( !buffer ) return;

			if ( currentType === 'exact' ) {
				highlightedText.appendChild(createHighlightMark(buffer, 'posthilit'));
			} else if ( currentType === 'normalized' ) {
				highlightedText.appendChild(createHighlightMark(buffer, 'posthilit marked-by-normalization'));
			} else {
				highlightedText.appendChild(document.createTextNode(buffer));
			}
			buffer = '';
		};

		for (let i = 0; i < textChars.length; i++) {
			const originalChar = textChars[i];
			const spanStart = normalizedTextOffset;
			const spanEnd = normalizedTextOffset + normalizedChars[i].length; // UTF-16 length in normalized space
			normalizedTextOffset = spanEnd; // Advance cursor in normalized space

			let highlightType = null; // null, 'exact', or 'normalized'

			for (const [matchStart, matchEnd] of matchSpans) {
				const overlapStart = Math.max(spanStart, matchStart);
				const overlapEnd = Math.min(spanEnd, matchEnd);

				for (let normalizedTextPosition = overlapStart; normalizedTextPosition < overlapEnd; normalizedTextPosition++) {
					const normalizedQueryPosition = normalizedTextPosition - matchStart;
					const queryIndex = normalizedQueryOffsetMap[normalizedQueryPosition];
					if ( (queryIndex >= 0 && queryIndex < queryChars.length) && (originalChar === queryChars[queryIndex] || originalChar.toLowerCase() === queryChars[queryIndex].toLowerCase()) ) {
						highlightType = 'exact';
						break;
					} else {
						highlightType = 'normalized'; // It's a normalization match (e.g., 'æ' vs 'ae')
					}
				}
				if ( highlightType ) break;
			}

			if ( highlightType !== currentType ) {
				flushBuffer();
				currentType = highlightType;
			}
			buffer += originalChar;
		}

		flushBuffer();
		return highlightedText;
	}

	/**
	 * Render the autocomplete results into the result box using safe DOM APIs (no innerHTML).
	 * Each result shows topic title and forum name.
	 * This function is called after fetching results from the server or using cached data.
	 * It handles the following:
	 * - Resets the active index for keyboard navigation
	 * - Clears previous results
	 * - Creates a document fragment to minimize DOM reflows
	 * - Iterates over the results, creating a new item for each topic
	 * - Applies alternating row styles for better readability
	 * - Highlights matches in topic titles using the `highlightMatch` function
	 * - Sets data-href attributes handled by the global click handler in skrypty.js
	 * - Updates the result box visibility based on the number of results
	 * - Announces the number of results to screen readers
	 */
	function renderResults(data, query) {
		const results = data?.topics;

		if ( !config || !Array.isArray(results) ) {
			console.warn("Unexpected data format from server:", data);
			return;
		}

		resetActiveIndex();

		const fragment = document.createDocumentFragment(); // Use fragment to minimize DOM reflows
		const { queryChars, normalizedQuery, normalizedQueryOffsetMap } = prepareNormalizedQuery(query);

		results.forEach((topic, index) => {
			const topicId = Number(topic.id);
			const topicForumId = Number(topic.forum_id);
			const lastPostId = Number(topic.topic_last_post_id);

			if ( !Number.isInteger(topicId) || !Number.isInteger(topicForumId) || !Number.isInteger(lastPostId) ) return;

			const item = document.createElement('div');
			const rowClass = (index % 2 === 0) ? 'm-row2' : 'm-row1'; // Alternate row styling
			const isUnread = Boolean(topic.unread);
			const readClass = isUnread ? 'unread' : 'read';

			const topicUrl = isUnread
				? `${config.rootPath}viewtopic.php?t=${topicId}&view=unread#unread`
				: `${config.rootPath}viewtopic.php?t=${topicId}`;
			const forumUrl = `${config.rootPath}viewforum.php?f=${topicForumId}`;
			const lastPostUrl = `${config.rootPath}viewtopic.php?p=${lastPostId}#p${lastPostId}`;

			const topicTooltip = isUnread ? config.viewNewestPost : config.viewTopic;

			item.className = `flex ${rowClass} m-list-all autocomplete-item`;

			item.id = `autocomplete-item-${index}`;
			item.setAttribute('role', 'option');
			item.setAttribute('aria-selected', 'false');

			// Left side: topic title + forum name
			const leftDiv = document.createElement('div');
			leftDiv.className = `m-list-left`;
			leftDiv.title = topicTooltip;
			leftDiv.dataset.href = topicUrl;

			const topicLink = document.createElement('a');
			topicLink.href = topicUrl;
			topicLink.tabIndex = -1;
			topicLink.className = `flex topictitle ${readClass} m-list-left-top`;
			topicLink.appendChild(highlightMatch(String(topic.title ?? ''), query, queryChars, normalizedQuery, normalizedQueryOffsetMap));

			const metaSpan = document.createElement('span');
			metaSpan.className = `flex meta m-list-left-bottom`;

			const forumLink = document.createElement('a');
			forumLink.href = forumUrl;
			forumLink.tabIndex = -1;
			forumLink.className = `topic-forumtitle ${readClass}`;
			forumLink.title = config.jumpToForum;
			forumLink.textContent = String(topic.forum ?? '');

			leftDiv.appendChild(topicLink);
			leftDiv.appendChild(metaSpan);
			metaSpan.appendChild(forumLink);

			// Right side: go to last post
			const rightDiv = document.createElement('div');
			rightDiv.className = `flex meta m-list-right lastpost`;
			rightDiv.title = config.goToLastPost;
			rightDiv.dataset.href = lastPostUrl;

			const rightTop = document.createElement('div');
			rightTop.className = `m-list-right-top`;

			const lastPostLink = document.createElement('a');
			lastPostLink.href = lastPostUrl;
			lastPostLink.tabIndex = -1;
			if ( config.goToLastPost ) {
				lastPostLink.setAttribute('aria-label', config.goToLastPost);
			}

			const lastPostIcon = document.createElement('i');
			lastPostIcon.className = `fa fa-fast-forward fa-lg`;
			lastPostIcon.setAttribute('aria-hidden', 'true');

			rightTop.appendChild(lastPostLink);
			lastPostLink.appendChild(lastPostIcon);

			const rightBottom = document.createElement('div');
			rightBottom.className = `m-list-right-bottom`;

			rightDiv.appendChild(rightTop);
			rightDiv.appendChild(rightBottom);

			item.appendChild(leftDiv);
			item.appendChild(rightDiv);

			fragment.appendChild(item); // Append to fragment, not DOM
		});

		resultBox.replaceChildren(fragment); // Clear previous results and append to DOM once

		const hasResults = resultBox.children.length > 0;
		resultBox.classList.toggle('is-open', hasResults); // Show or hide box
		searchBox.setAttribute('aria-expanded', hasResults ? 'true' : 'false');

		// Announce server-localized status (using phpBB PLURAL_RULE) to screen readers
		if ( statusBox ) {
			statusBox.textContent = (typeof data.status === 'string') ? data.status : '';
		}
	}

	// Simple in-memory LRU cache using Map to preserve insertion/access order (case-insensitive keys)
	const cache = new Map();

	/**
	 * Retrieve cached results for a query (case-insensitive) and refresh its LRU position.
	 */
	function getFromCache(query) {
		const cacheKey = query.toLowerCase();
		if ( !cache.has(cacheKey) ) { return undefined; }

		const results = cache.get(cacheKey);
		cache.delete(cacheKey);
		cache.set(cacheKey, results); // Mark as most recently used
		return results;
	}

	/**
	 * Add a query and its result set to the cache (case-insensitive).
	 * If the cache exceeds the maximum size, evict the least recently used entry.
	 * This keeps the cache size manageable and ensures we don't use too much memory.
	 */
	function addToCache(query, results) {
		const cacheKey = query.toLowerCase();
		if ( cache.has(cacheKey) ) {
			cache.delete(cacheKey);
		}
		cache.set(cacheKey, results);
		if ( cache.size > MAX_CACHE_ENTRIES ) {
			const firstKey = cache.keys().next().value;
			cache.delete(firstKey); // Evict the least recently used cached query
		}
	}

	/**
	 * Fetch results from the server or use cache if available.
	 * This function is responsible for:
	 * - Checking if the query is already cached
	 * - If cached, rendering results immediately
	 * - If not cached, making an AJAX request to fetch results
	 * - Handling aborts for previous requests
	 */
	let abortController = null;
	let currentVersion = 0; // Tracks the latest request version

	function fetchResults(query) {
		if ( !config ) return;

		const version = ++currentVersion; // Bump version for every new query
		const startTime = performance.now();

		// Abort any previous fetch request
		if ( abortController ) {
			abortController.abort();
			abortController = null;
		}

		// Check cache first and render results if available, skipping the AJAX request
		const cachedResults = getFromCache(query);
		if ( cachedResults !== undefined ) {
			renderResults(cachedResults, query);
			console.log(`(cached) Fetch + render: ${performance.now() - startTime} ms`);
			return;
		}

		const controller = new AbortController();
		abortController = controller;

		// Make the AJAX request to fetch results with proper headers and abort signal
		fetch(config.ajaxUrlPrefix + encodeURIComponent(query), {
			headers: {
				'X-Requested-With': 'XMLHttpRequest'
			},
			signal: controller.signal, // Pass the abort signal
		})
		.then(async res => {
			const contentType = (res.headers.get('content-type') || '').split(';')[0].trim().toLowerCase();
			// Handle HTTP errors and attempt to parse JSON error messages if available
			if ( !res.ok ) {
				let errMsg = `HTTP error ${res.status}`;
				if ( contentType === 'application/json' ) {
					try {
						// Attempt to parse JSON error message
						const errData = await res.json();
						if ( errData && typeof errData.error === 'string' ) {
							errMsg += `: ${errData.error}`;
						}
					} catch {
						// Ignore malformed error JSON and keep the HTTP status message
					}
				}
				throw new Error(errMsg);
			}

			if ( contentType !== 'application/json' ) {
				throw new Error(`Expected JSON response, got "${contentType || 'unknown'}" (HTTP ${res.status})`);
			}

			return res.json();
		})
		.then(data => {
			// Validate that the response contains a topics array
			if ( !data || typeof data !== 'object' || !Array.isArray(data.topics) ) {
				console.warn("Unexpected search result format", data);
				if ( version === currentVersion ) {
					hideResultsBox();
				}
				return;
			}

			// Only render if this is the latest version and the input value still matches the requested query (to avoid race conditions with fast typing)
			if ( version === currentVersion && searchBox.value.trim() === query ) {
				addToCache(query, data);
				renderResults(data, query);
				console.log(`(ajax) Fetch + render: ${performance.now() - startTime} ms`);
			} else {
				console.log(`Ignored stale or invalid result for query: ${query}`);
			}
		})
		.catch(err => {
			if ( err.name === 'AbortError' ) {
				console.log('Fetch aborted for query:', query);
			} else {
				console.error("Error fetching search results:", err);
				if ( version === currentVersion ) {
					hideResultsBox(); // Hide results box on error if this is the latest request
				}
			}
		})
		.finally(() => {
			if ( abortController === controller ) {
				abortController = null;
			}
		});
	}

	/**
	 * Event handler: triggers when user types in the search box.
	 * Debounces the input and fetches results if query length is within valid bounds.
	 */
	let debounceTimer = null; // Debounce timer ID used to delay fetch calls during fast typing

	searchBox.addEventListener('input', function () {
		const query = this.value.trim();

		if ( !isValidQueryLength(query) ) {
			cancelPendingSearch();
			hideResultsBox();

			return;
		}

		resetActiveIndex();
		if ( debounceTimer ) { clearTimeout(debounceTimer); } // Clear previous timer

		debounceTimer = setTimeout(() => {
			debounceTimer = null;
			fetchResults(query);
		}, DEBOUNCE_DELAY_MS); // Wait DEBOUNCE_DELAY_MS after user stops typing
	});

	/**
	 * Keyboard navigation handler:
	 * ArrowDown/ArrowUp: Navigate through results
	 * Enter: Select the currently highlighted result
	 * Escape: Clear the search box and hide results
	 * This allows users to navigate the autocomplete results using the keyboard for better accessibility and user experience.
	 */
	searchBox.addEventListener('keydown', function (e) {
		if ( e.key === 'Escape' ) {
			this.value = '';
			cancelPendingSearch();
			hideResultsBox();
			return;
		}

		const isArrow = (e.key === 'ArrowDown' || e.key === 'ArrowUp');
		if ( !isArrow && e.key !== 'Enter' ) return;
		if ( !resultBox.classList.contains('is-open') ) return;

		const items = resultBox.children;
		if ( !items.length ) return;

		if ( isArrow ) {
			e.preventDefault();
			activeIndex = (e.key === 'ArrowDown')
				? (activeIndex + 1) % items.length
				: (activeIndex <= 0 ? items.length - 1 : activeIndex - 1);
			updateActive(items);
		} else if ( activeIndex >= 0 ) {
			e.preventDefault();
			const link = items[activeIndex]?.querySelector('a.topictitle');
			if ( link ) { window.location.href = link.href; }
		}
	});

	/**
	 * Focus handler: re-renders cached results when returning focus to the search box,
	 * so users can see autocomplete results again without having to retype the query.
	 */
	searchBox.addEventListener('focus', function () {
		const query = this.value.trim();
		if ( isValidQueryLength(query) ) {
			const cachedResults = getFromCache(query);
			if ( cachedResults !== undefined ) {
				renderResults(cachedResults, query);
			}
		}
	});

	/**
	 * Update active item:
	 * - Highlights the currently active result item
	 * - Scrolls it into view if necessary
	 * - Sets aria-selected attribute for accessibility
	 * - Updates aria-activedescendant attribute on the search box
	 * This function is called whenever the active index changes due to keyboard navigation.
	 * It ensures that the user can see which result is currently selected,
	 * and it provides a smooth user experience by scrolling the active item into view.
	 * It also updates ARIA attributes to improve accessibility for screen readers.
	 */
	function updateActive(items) {
		if ( activeItem ) {
			activeItem.classList.remove('active');
			activeItem.setAttribute('aria-selected', 'false');
			activeItem = null;
		}

		const nextItem = (activeIndex >= 0) ? items[activeIndex] : null;
		if ( nextItem ) {
			nextItem.classList.add('active');
			nextItem.setAttribute('aria-selected', 'true');
			nextItem.scrollIntoView({ block: 'nearest' });
			searchBox.setAttribute('aria-activedescendant', nextItem.id);
			activeItem = nextItem;
		} else {
			searchBox.removeAttribute('aria-activedescendant');
		}
	}

	/**
	 * Reset active index of the results list.
	 * This clears the 'active' class and aria-selected attributes from all items.
	 * It ensures that the autocomplete results are in a clean state when the user is not actively navigating through them.
	 * This is important for accessibility and user experience, as it prevents stale state from previous searches.
	 */
	function resetActiveIndex() {
		if ( activeItem ) {
			activeItem.classList.remove('active');
			activeItem.setAttribute('aria-selected', 'false');
			activeItem = null;
		}
		if ( activeIndex !== -1 ) {
			activeIndex = -1;
			searchBox.removeAttribute('aria-activedescendant');
		}
	}

	searchBox.addEventListener('click', resetActiveIndex);

	/**
	 * Click handler: hides the result box if clicked outside of it or the search box.
	 * This is important for user experience, as it allows users to dismiss the results easily.
	 * It also ensures that the results box does not remain open when the user clicks elsewhere on the page.
	 */
	document.addEventListener('click', (e) => {
		const isOpen = resultBox.classList.contains('is-open');
		if ( !isOpen && !debounceTimer && !abortController ) return;

		if ( !resultBox.contains(e.target) && e.target !== searchBox ) {
			cancelPendingSearch();
			if ( isOpen ) {
				hideResultsBox();
			}
		}
	});

	/**
	 * Cancel any scheduled debounce timer, abort any in-flight fetch request,
	 * and invalidate pending responses by bumping currentVersion.
	 */
	function cancelPendingSearch() {
		if ( debounceTimer ) {
			clearTimeout(debounceTimer);
			debounceTimer = null;
		}
		if ( abortController ) {
			abortController.abort();
			abortController = null;
		}
		currentVersion++;
	}

	/**
	 * Hide results box:
	 * - Hides the results container and updates aria-expanded
	 * - Clears rendered result nodes from DOM
	 * - Resets keyboard active index and removes aria-activedescendant
	 */
	function hideResultsBox() {
		resultBox.classList.remove('is-open');
		searchBox.setAttribute('aria-expanded', 'false');
		resultBox.replaceChildren();
		if ( statusBox ) { statusBox.textContent = ''; }
		resetActiveIndex();
	}

})(window, document);