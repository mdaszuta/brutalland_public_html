<?php
declare(strict_types=1);

namespace mdaszuta\topicsearch;

class ext extends \phpbb\extension\base
{
    public const PHPBB_MINIMUM = '3.3.19';
    public const PHP_MINIMUM = '8.0.0';

    public function is_enableable(): bool
    {
        return phpbb_version_compare(PHPBB_VERSION, self::PHPBB_MINIMUM, '>=')
            && version_compare(PHP_VERSION, self::PHP_MINIMUM, '>=');
    }

}
