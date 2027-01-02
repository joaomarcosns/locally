<?php

namespace App\GitHub;

use RuntimeException;

/** A failed GitHub request. The message names the step and the HTTP status only: it is safe to store and show. */
class GitHubException extends RuntimeException {}
