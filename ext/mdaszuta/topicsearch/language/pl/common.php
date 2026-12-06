<?php

/**
 * DO NOT CHANGE
 */
if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = [];
}

// DEVELOPERS PLEASE NOTE
//
// All language files should use UTF-8 as their encoding and the files must not contain a BOM.
//
// Placeholders can now contain order information, e.g. instead of
// 'Page %s of %s' you can (and should) write 'Page %1$s of %2$s', this allows
// translators to re-order the output of data while ensuring it remains correct
//
// You do not need this where single placeholders are used, e.g. 'Message %d' is fine
// equally where a string contains only two placeholders which are used to wrap text
// in a url you again do not need to specify an order e.g., 'Click %sHERE%s' is fine
//
// Some characters you may want to copy&paste:
// ’ » “ ” …
//

$lang = array_merge($lang, [
	'TOPICSEARCH_STATUS_NONE' => 'Nie znaleziono żadnych tematów.',
	'TOPICSEARCH_STATUS_ONE'  => 'Znaleziono 1 temat: %s. Użyj strzałek, aby nawigować.',
	'TOPICSEARCH_STATUS_FEW'  => 'Znaleziono %1$d tematy. Użyj strzałek, aby nawigować. Pierwszy wynik: %2$s.',
	'TOPICSEARCH_STATUS_MANY' => 'Znaleziono %1$d tematów. Użyj strzałek, aby nawigować. Pierwszy wynik: %2$s.',
]);
