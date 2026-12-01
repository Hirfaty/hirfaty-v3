<?php

namespace App\Services\Translation;

use RuntimeException;

/**
 * A translation could not be had: no key, Claude unreachable or refusing, or
 * an answer that does not hold together. The message is written for the
 * desk — the admin form shows it as it is.
 */
class TranslationFailed extends RuntimeException {}
