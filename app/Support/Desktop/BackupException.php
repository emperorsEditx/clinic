<?php

namespace App\Support\Desktop;

use RuntimeException;

/** A backup or restore problem with a message that is safe to show to the user. */
class BackupException extends RuntimeException {}
