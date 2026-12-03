<?php
// phpn: http() transporti — faqat socket (http://). HTTPS bu target'da hali yo'q.

namespace Phpn\Net;

function __fetch_send(string $method, string $url, array $headers, ?string $body, float $timeout): array
{
    if (str_starts_with($url, 'https://')) {
        throw new FetchError("HTTPS bu platformada hali qo'llab-quvvatlanmaydi: $url", 0);
    }
    return __fetch_sock($method, $url, $headers, $body, $timeout);
}
