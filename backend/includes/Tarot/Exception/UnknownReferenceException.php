<?php

namespace Tarot\Exception;

use RuntimeException;

/**
 * A write names a row that isn't there, or no longer is: a deck's system, a
 * spread's category. The Data layer throws it from the write itself, so one
 * deleted just after the controller looked is still answered with a 422.
 */
class UnknownReferenceException extends RuntimeException {}
