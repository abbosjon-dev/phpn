<?php
// phpn: curl functions. The request itself runs in C (runtime/mod_curl.c, libcurl) — __curl_perform().

final class CurlHandle
{
    /** @internal */ public array $__opts = [];
    /** @internal */ public array $__info = [];
    /** @internal */ public int $__errno = 0;
    /** @internal */ public string $__error = '';
}

function curl_init(?string $url = null): CurlHandle
{
    $h = new CurlHandle();
    if ($url !== null) {
        $h->__opts[CURLOPT_URL] = $url;
    }
    return $h;
}

function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool
{
    if ($option === CURLOPT_POSTFIELDS && is_array($value)) {
        $value = http_build_query($value); // note: PHP itself sends an array as multipart
    }
    if ($option === CURLOPT_POSTFIELDS && !isset($handle->__opts[CURLOPT_CUSTOMREQUEST])) {
        $handle->__opts[CURLOPT_POST] = 1;
    }
    $handle->__opts[$option] = is_bool($value) ? (int)$value : $value;
    return true;
}

function curl_setopt_array(CurlHandle $handle, array $options): bool
{
    foreach ($options as $k => $v) {
        curl_setopt($handle, $k, $v);
    }
    return true;
}

function curl_exec(CurlHandle $handle): string|bool
{
    $r = __curl_perform($handle->__opts);
    $handle->__info = $r['info'];
    $handle->__errno = $r['errno'];
    $handle->__error = $r['error'];
    if ($r['errno'] !== 0) {
        return false;
    }
    if (!empty($handle->__opts[CURLOPT_RETURNTRANSFER])) {
        return $r['body'];
    }
    echo $r['body'];
    return true;
}

function curl_getinfo(CurlHandle $handle, ?int $option = null): mixed
{
    if ($option === null) {
        return $handle->__info;
    }
    $map = [
        CURLINFO_EFFECTIVE_URL => 'url', CURLINFO_HTTP_CODE => 'http_code', CURLINFO_CONTENT_TYPE => 'content_type',
        CURLINFO_TOTAL_TIME => 'total_time', CURLINFO_HEADER_SIZE => 'header_size', CURLINFO_REDIRECT_COUNT => 'redirect_count',
        CURLINFO_SIZE_DOWNLOAD => 'size_download', CURLINFO_SIZE_UPLOAD => 'size_upload', CURLINFO_PRIMARY_IP => 'primary_ip',
        CURLINFO_PRIMARY_PORT => 'primary_port', CURLINFO_CONNECT_TIME => 'connect_time', CURLINFO_NAMELOOKUP_TIME => 'namelookup_time',
        CURLINFO_REDIRECT_URL => 'redirect_url', CURLINFO_REQUEST_SIZE => 'request_size',
    ];
    return isset($map[$option]) ? ($handle->__info[$map[$option]] ?? false) : false;
}

function curl_errno(CurlHandle $handle): int
{
    return $handle->__errno;
}

function curl_error(CurlHandle $handle): string
{
    return $handle->__error;
}

function curl_reset(CurlHandle $handle): void
{
    $handle->__opts = [];
}

function curl_close(CurlHandle $handle): void
{
}

function curl_strerror(int $code): ?string
{
    return [0 => 'No error', 6 => "Couldn't resolve host name", 7 => "Couldn't connect to server", 28 => 'Timeout was reached'][$code] ?? "Error $code";
}
