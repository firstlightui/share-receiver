<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver;

enum SharedItemKind: string
{
    /** A file, including photos and videos, copied into the inbox. */
    case File = 'file';

    /** A web link. */
    case Url = 'url';

    /** Plain text. */
    case Text = 'text';
}
