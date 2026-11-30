<?php

namespace Handler;

use RuntimeException;

/**
 * This class is just a thin wrapper around RuntimeException to indicate that the exception should be shown to the user.
 * The page that catches it can display the message returned by {@link https://www.php.net/manual/en/exception.getmessage.php getMessage()}.
 * @see RuntimeException
 */
final class UserError extends RuntimeException
{
}
