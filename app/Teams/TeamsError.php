<?php

namespace App\Teams;

use RuntimeException;

/** Microsoft said no, in words an admin can act on. */
class TeamsError extends RuntimeException
{
}
