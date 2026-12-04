<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** No self-hosted playback URL can be built: no CDN domain, or no active proxy for it to reach. */
class NoCdnNodeAvailableException extends RuntimeException {}
