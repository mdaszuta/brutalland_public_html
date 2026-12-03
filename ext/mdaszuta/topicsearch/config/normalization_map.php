<?php
declare(strict_types=1);
/**
 * Normalization map for special characters to ASCII equivalents.
 * This is used to normalize search queries and topic titles for better matching.
 * IMPORTANT: All keys are non-ASCII characters, and values are their ASCII replacements.
 */

return [
    'ß' => 'ss', 'ẞ' => 'ss', 'þ' => 'th', 'ƿ' => 'w', 'ð' => 'd', 'ø' => 'o',
    'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'ı' => 'i', '§' => 's',
    'µ' => 'u', '¡' => '!', '¿' => '?',
];