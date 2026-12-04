<?php
declare(strict_types=1);
/**
 * Normalization map for special characters to ASCII equivalents.
 * This is used to normalize search queries and topic titles for better matching.
 * IMPORTANT: All keys must be non-ASCII characters, and values must be non-empty, lowercase ASCII replacements.
 */

return [
    'ß' => 'ss', 'ẞ' => 'ss', 'þ' => 'th', 'ƿ' => 'w', 'ð' => 'd', 'ø' => 'o',
    'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'ı' => 'i', '§' => 's',
    'µ' => 'u', '¡' => '!', '¿' => '?',
];