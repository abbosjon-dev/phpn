<?php

declare(strict_types=1);

namespace Blog;

/**
 * multipart/form-data (RFC 7578) bodies: form fields and uploaded files. The server hands the application the raw
 * request body; this splits it into parts. File names are kept only as text to show — never used as paths.
 */
final class Multipart
{
    /**
     * @param array<string, string> $fields
     * @param array<string, array{name: string, type: string, data: string}> $files the first file of each field
     * @param array<string, list<array{name: string, type: string, data: string}>> $fileLists every file of each field
     *        (<input type="file" multiple name="images[]">)
     */
    private function __construct(public readonly array $fields, public readonly array $files, public readonly array $fileLists = [])
    {
    }

    /** whether a Content-Type header is multipart/form-data */
    public static function is(string $contentType): bool
    {
        return stripos($contentType, 'multipart/form-data') === 0;
    }

    /** parses $body; an unparseable body gives no fields and no files */
    public static function parse(string $body, string $contentType): self
    {
        if (!self::is($contentType) || !preg_match('/;\s*boundary=(?:"([^"]{1,70})"|([^\s;]{1,70}))/i', $contentType, $m)) {
            return new self([], []);
        }
        $boundary = '--' . ($m[1] !== '' ? $m[1] : $m[2]);
        $fields = [];
        $files = [];
        $lists = [];
        $parts = explode("\r\n" . $boundary, "\r\n" . $body);
        array_shift($parts); // preamble
        foreach ($parts as $part) {
            if (str_starts_with($part, '--')) {
                break; // the closing delimiter
            }
            $part = (string)preg_replace('/^[ \t]*\r\n/', '', $part, 1);
            $end = strpos($part, "\r\n\r\n");
            if ($end === false) {
                continue;
            }
            $headers = [];
            foreach (explode("\r\n", substr($part, 0, $end)) as $line) {
                [$k, $v] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
                $headers[strtolower($k)] = $v;
            }
            $data = substr($part, $end + 4);
            $disposition = $headers['content-disposition'] ?? '';
            if (!preg_match('/^form-data\s*;/i', $disposition) || !preg_match('/;\s*name="([^"]*)"/i', $disposition, $n)) {
                continue;
            }
            if (preg_match('/;\s*filename="([^"]*)"/i', $disposition, $f)) {
                $file = ['name' => $f[1], 'type' => $headers['content-type'] ?? 'application/octet-stream', 'data' => $data];
                $files[$n[1]] ??= $file;
                $lists[$n[1]][] = $file;
            } else {
                $fields[$n[1]] ??= $data;
            }
        }
        return new self($fields, $files, $lists);
    }
}
