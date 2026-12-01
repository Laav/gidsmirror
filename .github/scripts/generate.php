<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
ini_set('memory_limit', '512M');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
function logLine(string $message): void { echo $message . PHP_EOL; }
function downloadToFile(string $url, string $path, string $userAgent, int $timeout): array
{
    $fp = fopen($path, 'wb');
    if ($fp === false) {
        return ['ok' => false, 'code' => 0, 'error' => 'Kan tijdelijk bestand niet openen', 'retryable' => false];
    }

    $ch = curl_init($url);
    if ($ch === false) {
        fclose($fp);
        return ['ok' => false, 'code' => 0, 'error' => 'Kan cURL niet initialiseren', 'retryable' => false];
    }

    $options = [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_FAILONERROR    => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,

        /*
         * Het bronbestand is al gzip: nooit laten (de)comprimeren door cURL of
         * de server. Zonder dit kan een bestand dubbel gegzipt (of ongemerkt
         * uitgepakt) op schijf belanden en faalt TiviMate bij het uitpakken.
         */
        CURLOPT_HTTP_CONTENT_DECODING => false,
        CURLOPT_HTTPHEADER            => ['Accept-Encoding: identity'],
    ];

    // Alleen HTTPS toestaan, ook na redirects (PHP 8.2+ / libcurl 7.85+)
    if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
        $options[CURLOPT_PROTOCOLS_STR]       = 'https';
        $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
    } else {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
    }

    curl_setopt_array($ch, $options);

    $success = curl_exec($ch) !== false;
    $error   = curl_error($ch);
    $errno   = curl_errno($ch);
    $code    = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    // Geen curl_close(): deprecated sinds PHP 8.5 en al sinds 8.0 zonder effect.
    // De handle wordt automatisch vrijgegeven.
    unset($ch);
    fclose($fp);

    if ($success && $code === 200) {
        return ['ok' => true, 'code' => $code, 'error' => '', 'retryable' => false];
    }

    if ($success) {
        $error = "HTTP status {$code}";
    } elseif ($code > 0 && $error === '') {
        $error = "HTTP status {$code}";
    }

    // Netwerkfouten (code 0), time-outs, 408/429 en 5xx zijn het proberen waard;
    // 401/403/404 en permanente fouten (ongeldige URL, SSL-certificaat) niet.
    $permanentCurlErrors = [3, 58, 59, 60, 77, 83]; // URL, client/CA-cert, SSL-verificatie
    $retryable = !$success
        && !in_array($errno, $permanentCurlErrors, true)
        && ($code === 0 || $code === 408 || $code === 429 || $code >= 500);

    return ['ok' => false, 'code' => $code, 'error' => $error, 'retryable' => $retryable];
}

/**
 * Controleert dat $path een complete, niet-corrupte gzip-stream is die
 * XML (EPG) bevat. Leest in blokken, dus constant geheugengebruik.
 *
 * @return string|null Foutmelding, of null als alles klopt
 */
function validateGzipXml(string $path, int $maxUncompressedBytes = 1073741824): ?string
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return 'Kan bestand niet lezen voor validatie';
    }

    $context = inflate_init(ZLIB_ENCODING_GZIP);
    if ($context === false) {
        fclose($handle);
        return 'Kan gzip-validatie niet initialiseren';
    }

    $head  = '';
    $total = 0;

    while (!feof($handle)) {
        $chunk = fread($handle, 262144);
        if ($chunk === false) {
            fclose($handle);
            return 'Leesfout tijdens gzip-validatie';
        }
        if ($chunk === '') {
            continue;
        }

        $out = @inflate_add($context, $chunk);
        if ($out === false) {
            fclose($handle);
            return 'Corrupte gzip-data';
        }

        $total += strlen($out);
        if ($total > $maxUncompressedBytes) {
            fclose($handle);
            return 'Uitgepakte inhoud is onredelijk groot (mogelijk gzip-bom)';
        }
        if (strlen($head) < 1024) {
            $head .= substr($out, 0, 1024 - strlen($head));
        }
        if (inflate_get_status($context) === ZLIB_STREAM_END) {
            break;
        }
    }
    fclose($handle);

    if (inflate_get_status($context) !== ZLIB_STREAM_END) {
        return 'Onvolledig gzip-bestand (stream niet correct afgesloten)';
    }

    $head = ltrim($head, "\xEF\xBB\xBF \t\r\n");
    if (preg_match('/\A(?:<\?xml|<!DOCTYPE\s+tv|<tv[\s>])/i', $head) !== 1) {
        return 'Uitgepakte inhoud lijkt geen XMLTV-bestand (dubbel gegzipt of foutpagina?)';
    }

    $reader = new XMLReader();
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        if (!$reader->open('compress.zlib://' . $path, null, LIBXML_NONET | LIBXML_COMPACT)) return 'XMLTV openen mislukt';
        $root = false; $closed = false; $channels = 0; $programmes = 0;
        while ($reader->read()) {
            if ($reader->depth === 0 && $reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name !== 'tv') return 'XMLTV-root ongeldig';
                $root = true;
            }
            if ($reader->depth === 0 && $reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'tv') $closed = true;
            if ($reader->depth === 1 && $reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name === 'channel') $channels++;
                if ($reader->name === 'programme') $programmes++;
            }
        }
        foreach (libxml_get_errors() as $error) if ($error->level >= LIBXML_ERR_ERROR) return 'XMLTV parsefout';
        if (!$root || !$closed || !$channels || !$programmes) return 'XMLTV leeg of onvolledig';
    } finally { $reader->close(); libxml_clear_errors(); libxml_use_internal_errors($previous); }
    return null;
}

function channelCountry(string $id, string $xml): ?string
{
    $aliases = ['nl'=>'NL','nld'=>'NL','netherlands'=>'NL','nederland'=>'NL','be'=>'BE','bel'=>'BE','belgium'=>'BE','belgie'=>'BE','belgië'=>'BE','lu'=>'LU','lux'=>'LU','luxembourg'=>'LU','de'=>'DE','deu'=>'DE','germany'=>'DE','deutschland'=>'DE','fr'=>'FR','fra'=>'FR','france'=>'FR','it'=>'IT','ita'=>'IT','italy'=>'IT','italia'=>'IT','es'=>'ES','esp'=>'ES','spain'=>'ES','españa'=>'ES','uk'=>'GB','gb'=>'GB','gbr'=>'GB','united kingdom'=>'GB','england'=>'GB','scotland'=>'GB','wales'=>'GB','northern ireland'=>'GB'];
    if (preg_match('~<country(?:\s[^>]*)?>\s*([^<]+)\s*</country>~i', $xml, $m)) {
        return $aliases[strtolower(trim(html_entity_decode($m[1], ENT_XML1, 'UTF-8')))] ?? null;
    }
    // iptv-org style IDs: BBCOne.uk, NPO1.nl; also country-prefixed IDs.
    if (preg_match('~[._:@-]([a-z]{2,3})$~i', $id, $m) && isset($aliases[strtolower($m[1])])) return $aliases[strtolower($m[1])];
    if (preg_match('~^([a-z]{2,3})[._:@|-]~i', $id, $m)) return $aliases[strtolower($m[1])] ?? null;
    return null;
}

function makeLightEpg(string $source, string $destination): void
{
    if (!class_exists('XMLReader')) throw new RuntimeException('Light EPG vereist PHP XMLReader');
    $reader = new XMLReader();
    $old = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $out = null;
    $selected = []; $counts = []; $unknown = 0; $programmes = 0; $seenProgramme = false; $root = false; $closed = false;
    try {
        if (!$reader->open('compress.zlib://' . $source, null, LIBXML_NONET | LIBXML_COMPACT)) throw new RuntimeException('Light XML openen mislukt');
        $out = gzopen($destination, 'wb9');
        if (!$out) throw new RuntimeException('Light gzip openen mislukt');
        $write = static function(string $s) use ($out): void { if (gzwrite($out, $s) !== strlen($s)) throw new RuntimeException('Light gzip schrijffout'); };
        $write("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) continue;
            if ($reader->depth === 0 && $reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name !== 'tv' || $root) throw new RuntimeException('Onverwachte XMLTV-root');
                $root = true; $tag = '<tv';
                if ($reader->moveToFirstAttribute()) {
                    do { $tag .= ' ' . $reader->name . '="' . htmlspecialchars($reader->value, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"'; } while ($reader->moveToNextAttribute());
                    $reader->moveToElement();
                }
                $write($tag . ">\n");
            } elseif ($reader->depth === 0 && $reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'tv') {
                $closed = true; $write("</tv>\n");
            } elseif ($reader->depth === 1 && $reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name === 'channel') {
                    if ($seenProgramme) throw new RuntimeException('XMLTV-zenders staan na programma’s');
                    $id = $reader->getAttribute('id') ?? '';
                    $xml = $reader->readOuterXml();
                    $country = channelCountry($id, $xml);
                    if ($country === null) { $unknown++; continue; }
                    if ($id === '') continue;
                    $selected[$id] = true; $counts[$country] = ($counts[$country] ?? 0) + 1;
                    $write($xml . "\n");
                } elseif ($reader->name === 'programme') {
                    $seenProgramme = true;
                    if (isset($selected[$reader->getAttribute('channel') ?? ''])) {
                        $write($reader->readOuterXml() . "\n"); $programmes++;
                    }
                }
            }
        }
        foreach (libxml_get_errors() as $err) if ($err->level >= LIBXML_ERR_ERROR) throw new RuntimeException('Light XML parsefout: ' . trim($err->message));
        if (!$root || !$closed || !$selected || !$programmes) throw new RuntimeException('Light EPG leeg of onvolledig; landcodes controleren');
        if (!gzclose($out)) throw new RuntimeException('Light gzip afsluiten mislukt');
        $out = null;
        if (validateGzipXml($destination) !== null) throw new RuntimeException('Light gzip validatie mislukt');
        ksort($counts);
        logLine('Light EPG: ' . json_encode($counts) . "; {$programmes} programma’s; {$unknown} zenders niet herkend of buiten selectie");
    } finally {
        if (is_resource($out)) gzclose($out);
        $reader->close(); libxml_clear_errors(); libxml_use_internal_errors($old);
    }
}


require __DIR__ . '/epg-stats.php';
function fetchSource(string $kind, string $path): void {
    $url = getenv(strtoupper($kind) . '_URL');
    if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https') throw new RuntimeException('HTTPS-bronsecret ontbreekt of is ongeldig');
    for ($i=1; $i<=3; $i++) {
        $r = downloadToFile($url, $path, getenv('EPG_HTTP_UA') ?: 'TiviMate/5.2.0 (Android 9)', 180);
        if ($r['ok'] && filesize($path) > 0) {
            if (filesize($path) > 256*1024*1024) throw new RuntimeException('Bronbestand groter dan veiligheidslimiet');
            $error = validateGzipXml($path);
            if ($error === null) return;
            logLine('Bronvalidatie mislukt, poging ' . $i);
        } else {
            logLine('Brondownload mislukt, HTTP ' . $r['code'] . ', poging ' . $i);
            if (!$r['retryable']) break;
        }
        if ($i < 3) sleep(5*$i);
    }
    throw new RuntimeException('Geen geldige EPG-bron ontvangen');
}
try {
    $mode = $argv[1] ?? '';
    $out = $argv[2] ?? '';
    $names = ['eu'=>'eu-8k-epg.xml.gz','eu-light'=>'eu-8k-epg-light.xml.gz','world'=>'world-epg.xml.gz'];
    if (!isset($names[$mode]) || !is_dir($out) || !chdir($out)) throw new RuntimeException('Ongeldige uitvoermodus of uitvoermap');
    $target = $out . '/' . $names[$mode];
    $sourceAt = time();
    if ($mode === 'eu-light') {
        $repo = $argv[3] ?? '';
        $source = $repo . '/' . $names['eu'];
        $meta = json_decode((string) @file_get_contents($repo . '/epg-stats-eu.json'), true);
        $at = $meta['source_at'] ?? 0;
        if (is_int($at) && $at <= time() && time()-$at <= 7200 && is_file($source) && hash_file('sha256',$source) === ($meta['sha256'] ?? '') && validateGzipXml($source) === null) {
            $sourceAt = $at;
            logLine('Hergebruik recente EU FULL uit GitHub');
        } else {
            $source = $out . '/source.tmp';
            logLine('Geen recente geldige EU FULL op GitHub; bron rechtstreeks downloaden');
            fetchSource('eu', $source);
            $sourceAt = time();
        }
        makeLightEpg($source, $target);
    } else {
        fetchSource($mode, $target);
        $sourceAt = time();
    }
    if (filesize($target) > 100*1024*1024) throw new RuntimeException('GitHub bestandslimiet 100 MiB overschreden');
    collectPublishedStats($target, $mode, filesize($target), time());
    $statsPath = $out . '/epg-stats-' . $mode . '.json';
    $data = json_decode(file_get_contents($statsPath), true, 512, JSON_THROW_ON_ERROR);
    $data['source_at'] = $sourceAt;
    $data['sha256'] = hash_file('sha256',$target);
    statsWrite($mode, $data);
    logLine('EPG gereed: ' . filesize($target) . ' bytes; SHA256 ' . $data['sha256']);
} catch (Throwable $e) {
    // Never print exception details containing upstream URL or other secrets.
    fwrite(STDERR, 'EPG-generatie mislukt; controleer bronsecrets, HTTP-status en XMLTV-validatie.' . PHP_EOL);
    exit(1);
}
