<?php

namespace App\Exceptions;

use RuntimeException;

/** An e-mail or SMS could not be handed to the provider. Its message never contains personal data. */
class MessagingException extends RuntimeException {}
