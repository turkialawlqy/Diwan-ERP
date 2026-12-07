<?php

namespace App\Services\Assistant;

/** A failure the administrator should read in the message log (provider refused, key missing, file too large...). */
class AssistantException extends \RuntimeException {}
