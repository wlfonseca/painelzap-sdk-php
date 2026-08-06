<?php

namespace Painelzap\Laravel;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array sendMessage(string $to, string $message)
 * @method static array sendTemplate(string $to, string $templateId, array $variables = [])
 * @method static array sendMediaUrl(string $to, string $url, ?string $caption = null, ?string $mediaType = null, ?string $fileName = null, bool $ptt = false)
 * @method static array sendMediaFile(string $to, string $path, ?string $caption = null, ?string $mediaType = null, bool $ptt = false)
 * @method static array groups()
 * @method static array group(string $jid)
 * @method static array sendGroupMessage(string $groupId, string $message)
 * @method static array sendGroupTemplate(string $groupId, string $templateId, array $variables = [])
 * @method static array checkNumber(string $number)
 * @method static bool numberExists(string $number)
 *
 * @see \Painelzap\Painelzap
 */
class PainelzapFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'painelzap';
    }
}
