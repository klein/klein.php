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

namespace Klein;

use InvalidArgumentException;
use Klein\Exceptions\LockedResponseException;
use Klein\Exceptions\ResponseAlreadySentException;
use RuntimeException;

/**
 * Response
 */
class Response extends AbstractResponse
{

    /**
     * Methods
     */

    /**
     * Enable response chunking
     *
     * @link https://github.com/klein/klein.php/wiki/Response-Chunking
     * @link http://bit.ly/hg3gHb
     * @param string|null $str An optional string to send as a response "chunk"
     * @return static
     */
    public function chunk(?string $str = null): static
    {
        parent::chunk();

        if (null !== $str) {
            printf("%x\r\n", strlen($str));
            echo "$str\r\n";
            flush();
        }

        return $this;
    }

    /**
     * Dump a variable
     *
     * @param mixed $obj The variable to dump
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function dump(mixed $obj): static
    {
        if (is_array($obj) || is_object($obj)) {
            $obj = print_r($obj, true);
        }

        $this->append('<pre>' . htmlentities($obj, ENT_QUOTES) . "</pre><br />\n");

        return $this;
    }

    /**
     * Sends a file
     *
     * It should be noted that this method disables caching
     * of the response by default, as dynamically created
     * files responses are usually downloads of some type
     * and rarely make sense to be HTTP cached
     *
     * Also, this method removes any data/content that is
     * currently in the response body and replaces it with
     * the file's data
     *
     * @param string $path The path of the file to send
     * @param string|null $filename The file's name
     * @param string|null $mimetype The MIME type of the file
     * @return static
     * @throws RuntimeException Thrown if the file could not be read
     */
    public function file(string $path, ?string $filename = null, ?string $mimetype = null): static
    {
        if ($this->sent) {
            throw new ResponseAlreadySentException('Response has already been sent');
        }

        $this->body('');
        $this->noCache();

        if (null === $filename) {
            $filename = basename($path);
        }

        $fileExists = is_file($path) && is_readable($path);
        $fileSize = $fileExists ? filesize($path) : 0;

        if (null === $mimetype && $fileExists) {
            $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($fileInfo) {
                $mimetype = finfo_file($fileInfo, $path);
            }
        }

        $this->header('Content-Type', $mimetype ?? 'application/octet-stream');
        $this->header('Content-Disposition', $this->contentDisposition($filename));

        // If the response is to be chunked, then the content length must not be sent
        // see: https://www.w3.org/Protocols/rfc2616/rfc2616-sec4.html#sec4.4
        if (!$this->chunked) {
            $this->header('Content-Length', $fileSize);
        }

        // Send our response data
        $this->sendHeaders();

        $bytes_read = $fileExists ? readfile($path) : false;

        if (false === $bytes_read) {
            throw new RuntimeException('The file could not be read');
        }

        $this->sendBody();

        // Lock the response from further modification
        $this->lock();

        // Mark as sent
        $this->sent = true;

        // If there running FPM, tell the process manager to finish the server request/response handling
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        return $this;
    }

    /**
     * Build the Content-Disposition header value for a file download.
     *
     * A plain printable ASCII name without '"' or '\' is used as is. Any other name is made
     * safe: control characters are removed, '"' and '\' are escaped, and non-ASCII bytes are
     * replaced by '_' in "filename", with the real name sent in "filename*" (RFC 6266 / RFC 5987).
     *
     * @param string $filename
     * @return string
     */
    private function contentDisposition(string $filename): string
    {
        if (preg_match('/^[\x20\x21\x23-\x5B\x5D-\x7E]*$/D', $filename)) {
            return 'attachment; filename="' . $filename . '"';
        }

        $clean = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $filename);
        $fallback = (string)preg_replace('/[^\x20-\x7E]/', '_', $clean);

        $header = 'attachment; filename="' . addcslashes($fallback, '"\\') . '"';
        if ($fallback !== $clean) {
            $header .= "; filename*=UTF-8''" . rawurlencode($clean);
        }

        return $header;
    }

    /**
     * Sends an object as JSON or jsonp by providing the padding prefix
     *
     * It should be noted that this method disables caching
     * of the response by default, as JSON responses are usually
     * dynamic and rarely make sense to be HTTP cached
     *
     * Also, this method removes any data/content
     * currently in the response body and replaces it with
     * the passed JSON encoded object
     *
     * @param mixed $object The data to encode as JSON
     * @param string|null $jsonp_prefix The name of the JSON-P function prefix
     * @return static
     * @throws ResponseAlreadySentException If the response has already been sent
     * @throws LockedResponseException If the response is locked
     * @throws InvalidArgumentException If the JSON-P prefix is not a JavaScript identifier path
     */
    public function json(mixed $object, ?string $jsonp_prefix = null): static
    {
        // The JSON-P prefix is emitted as raw JavaScript and is often taken from the request
        // (e.g. "?callback=..."). Accept only identifier paths such as "cb" or "app.on_data",
        // so it can never inject code or break out of a <script> block.
        if (
            null !== $jsonp_prefix &&
            !preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*(?:\.[A-Za-z_$][A-Za-z0-9_$]*)*$/D', $jsonp_prefix)
        ) {
            throw new InvalidArgumentException('Invalid JSON-P prefix: it must be a JavaScript identifier path');
        }

        $this->body('');
        $this->noCache();

        $json = json_encode($object) ?: '';

        if (null !== $jsonp_prefix) {
            // Should ideally be application/json-p once adopted
            $this->header('Content-Type', 'text/javascript');
            $this->body("$jsonp_prefix($json);");
        } else {
            $this->header('Content-Type', 'application/json');
            $this->body($json);
        }

        $this->send();

        return $this;
    }
}
