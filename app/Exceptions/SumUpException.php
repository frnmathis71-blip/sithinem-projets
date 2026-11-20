<?php

namespace App\Exceptions;

use RuntimeException;

/** A SumUp call failed. The message is safe to log and to show to the restaurant (never the API key). */
class SumUpException extends RuntimeException {}
