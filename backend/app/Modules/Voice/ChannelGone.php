<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use RuntimeException;

/** The caller hung up (or the call server closed the conversation). */
final class ChannelGone extends RuntimeException {}
