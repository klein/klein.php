<?php
/**
 * Klein (klein.php) - A fast & flexible router for PHP
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/klein/klein.php
 * @license     MIT
 */

declare(strict_types=1);

namespace Klein\Exceptions;

use Klein\Routes\Route;
use OverflowException;

/**
 * DuplicateRouteNameException
 *
 * Exception used for when two different routes are registered with the same name
 */
class DuplicateRouteNameException extends OverflowException implements KleinExceptionInterface
{
    /**
     * Create an exception for a route name used by two routes
     *
     * @param string $name The duplicated route name
     * @param Route $existing The route that holds the name first
     * @param Route $duplicate The route that tries to take the name
     * @return self
     */
    public static function create(string $name, Route $existing, Route $duplicate): self
    {
        return new self(sprintf(
            'Route name "%s" is used by two routes: "%s" and "%s".',
            $name,
            $existing->originalPath,
            $duplicate->originalPath
        ));
    }
}
