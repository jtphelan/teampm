<?php

namespace App\Actions\Import\Teamwork;

use RuntimeException;

/**
 * The fetch gave up on purpose: Teamwork kept limiting it, refused the token, or a safety ceiling was reached.
 * Everything fetched so far is on disk, so a later run picks up where this one stopped.
 */
class TeamworkFetchStopped extends RuntimeException {}
