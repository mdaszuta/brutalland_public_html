<?php
declare(strict_types=1);
/**
 * Normalization map for special characters to ASCII equivalents.
 * This is used to normalize search queries and topic titles for better matching.
 * IMPORTANT: All keys must be non-ASCII characters, and values must be non-empty, lowercase ASCII replacements.
 * Both ß and ẞ (U+1E9E, added in Unicode 5.1) are mapped explicitly because MySQL collations
 * based on Unicode 4.0 (e.g. utf8_bin, utf8mb4_unicode_ci) do not convert ẞ to ß in SQL LOWER().
 * Both μ (U+03BC) and µ (U+00B5) are mapped to 'u' because they are distinct code points
 * (LOWER('Μ') produces μ, while LOWER('µ') remains µ).
 */

return [
	'ß' => 'ss', 'ẞ' => 'ss', 'þ' => 'th', 'ƿ' => 'w', 'ð' => 'd', 'đ' => 'd',
	'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'ı' => 'i', '§' => 's',
	'µ' => 'u', 'μ' => 'u', '¡' => '!', '¿' => '?',
];