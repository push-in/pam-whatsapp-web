<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Exception;

/** The media is larger than the limit given to `Message::downloadMedia()`; nothing was transferred to PHP. */
final class MediaTooLargeException extends WhatsAppException
{
    public function __construct(public readonly int $size, public readonly int $limit)
    {
        parent::__construct("Media has {$size} bytes, more than the limit of {$limit}.");
    }
}
