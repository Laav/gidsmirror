<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function statsWrite(string $region, array $data): void {
    $path = getcwd() . '/epg-stats-' . $region . '.json';
    $tmp = $path . '.tmp';
    try {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $path)) {
            throw new RuntimeException('Statistieken opslaan mislukt');
        }
    } finally { if (is_file($tmp)) @unlink($tmp); }
}

function statsTime(?string $value): ?int {
    if (!is_string($value) || !preg_match('/^\d{14} [+-]\d{4}$/D', $value)) return null;
    $date = DateTimeImmutable::createFromFormat('!YmdHis O', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date && ($errors === false || (!$errors['warning_count'] && !$errors['error_count'])) ? $date->getTimestamp() : null;
}

function statsCountry(string $id): ?string {
    // Only infer country from a delimited ISO-like suffix/prefix; never from names/language.
    $codes = explode(' ', 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW');
    if (preg_match('/[._:@-]([a-z]{2})$/iD', $id, $m) || preg_match('/^([a-z]{2})[._:@|-]/i', $id, $m)) {
        $code = strtoupper($m[1]);
        if ($code === 'UK') $code = 'GB';
        return in_array($code, $codes, true) ? $code : null;
    }
    return null;
}

function collectPublishedStats(string $path, string $region, int $publishedBytes, int $publishedAt): void {
    // Publish metadata first; a failed scan must not present old counts as current.
    $data = ['published_at'=>$publishedAt, 'bytes'=>$publishedBytes, 'complete'=>false];
    statsWrite($region, $data);
    if (!class_exists('XMLReader')) throw new RuntimeException('XMLReader ontbreekt');
    $reader = new XMLReader();
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $channels = []; $countries = []; $unknown = 0; $programmes = 0; $first = null; $last = null; $root = false; $closed = false;
    try {
        if (!$reader->open('compress.zlib://' . $path, null, LIBXML_NONET | LIBXML_COMPACT)) throw new RuntimeException('XMLTV openen mislukt');
        while ($reader->read()) {
            if ($reader->depth === 0 && $reader->name === 'tv') {
                if ($reader->nodeType === XMLReader::ELEMENT) { $root = true; if ($reader->isEmptyElement) $closed = true; }
                if ($reader->nodeType === XMLReader::END_ELEMENT) $closed = true;
            }
            if ($reader->depth !== 1 || $reader->nodeType !== XMLReader::ELEMENT) continue;
            if ($reader->name === 'channel') {
                $id = $reader->getAttribute('id') ?? '';
                if ($id === '' || isset($channels[$id])) continue;
                $channels[$id] = true;
                $country = statsCountry($id);
                if ($country === null) $unknown++; else $countries[$country] = ($countries[$country] ?? 0) + 1;
            } elseif ($reader->name === 'programme') {
                $programmes++;
                $start = statsTime($reader->getAttribute('start'));
                $stop = statsTime($reader->getAttribute('stop'));
                if ($start !== null) $first = $first === null ? $start : min($first, $start);
                if ($stop !== null) $last = $last === null ? $stop : max($last, $stop);
            }
        }
        foreach (libxml_get_errors() as $error) if ($error->level >= LIBXML_ERR_ERROR) throw new RuntimeException('XMLTV parse error');
        if (!$root || !$closed || !$channels || !$programmes) throw new RuntimeException('Onvolledige EPG-statistieken');
    } finally { $reader->close(); libxml_clear_errors(); libxml_use_internal_errors($previous); }
    ksort($countries);
    $data += ['channels'=>count($channels),'programmes'=>$programmes,'countries'=>$countries,'unknown'=>$unknown,'first'=>$first,'last'=>$last];
    $data['complete'] = true;
    statsWrite($region, $data);
}
