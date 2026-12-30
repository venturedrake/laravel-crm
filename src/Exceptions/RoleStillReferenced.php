<?php

namespace VentureDrake\LaravelCrm\Exceptions;

use RuntimeException;

/**
 * A team's copy of a default role is not deleted, because rows of the
 * application still refer to it through a foreign key. Deleting it would
 * delete those rows, or empty the column.
 */
class RoleStillReferenced extends RuntimeException {}
