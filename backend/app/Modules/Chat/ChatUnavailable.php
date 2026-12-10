<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use RuntimeException;

/** The model could not answer. The message is safe to show: it never carries provider details. */
final class ChatUnavailable extends RuntimeException
{
}
