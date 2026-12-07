<?php

use WpOrg\Requests\Requests;

/**
 * Bibliographic records from Bibliotekenes metadatabrønn (BMDB).
 *
 * Talks to the BMDB Cordata search API at <https://search.bmdb.no>. Credentials
 * are the required SecretSpec values BMDB_CORDATA_API_CLIENT_ID and
 * BMDB_CORDATA_API_CLIENT_SECRET.
 */
class BmdbSearch
{
    private const HOST = 'https://search.bmdb.no';
    private const TOKEN_URL = 'https://login.biblioteksentralen.no/oauth2/token';
    private const AUDIENCE = 'https://search.bmdb.no/cordata/';
    private const PAGE_SIZE = 50;

    /** Works filters that take agent ids: works the agent made, and works about the agent. */
    public const RELATIONS = ['creator', 'subject'];

    /**
     * @param string $relation One of RELATIONS.
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function publications(string $norafId, int $page, string $relation = 'creator'): array
    {
        if (!in_array($relation, self::RELATIONS, true)) {
            throw new InvalidArgumentException('Unknown relation: ' . $relation);
        }
        self::debug('publications noraf=' . $norafId . ' relation=' . $relation . ' page=' . $page);
        try {
            $token = self::accessToken();
        } catch (RuntimeException $e) {
            self::log('token error: ' . $e->getMessage());
            $status = $e->getCode() === 503 ? 503 : 502;
            return ['status' => $status, 'body' => ['error' => $e->getMessage()]];
        }

        $agents = self::getJson('/agents/search', [
            'filter' => ['noraf' => $norafId],
            'size' => 20,
        ], $token);
        if ($agents['status'] !== 200) {
            return ['status' => $agents['status'], 'body' => ['error' => self::problemMessage($agents['body'])]];
        }

        $agentIds = [];
        foreach ($agents['body']['results'] ?? [] as $result) {
            if (!empty($result['agent']['id'])) {
                $agentIds[] = (string) $result['agent']['id'];
            }
        }
        self::debug('agents ' . count($agentIds) . ($agentIds === [] ? '' : ' ids=' . implode(',', $agentIds)));
        if ($agentIds === []) {
            self::debug('agent response ' . self::summarize($agents['body']));
            return ['status' => 200, 'body' => [
                'agentFound' => false,
                'numberOfRecords' => 0,
                'records' => [],
                'nextPage' => null,
            ]];
        }

        $works = self::getJson('/works/search', [
            'filter' => [$relation => implode(',', $agentIds)],
            'sort' => 'publicationDate.desc',
            'size' => self::PAGE_SIZE,
            'page' => $page,
        ], $token);
        if ($works['status'] !== 200) {
            return ['status' => $works['status'], 'body' => ['error' => self::problemMessage($works['body'])]];
        }

        $data = $works['body'];
        $summaries = [];
        foreach ($data['results'] ?? [] as $result) {
            if (isset($result['work']) && is_array($result['work'])) {
                $summaries[] = $result['work'];
            }
        }

        // A WorkSummary only lists contributors to the work itself. Translators,
        // illustrators, narrators and others are on expressions or manifestations,
        // so fetch the full works to find the agent's roles there.
        $fullWorks = [];
        if ($relation === 'creator' && $summaries !== []) {
            $full = self::getJson('/works', ['ids' => implode(',', array_column($summaries, 'id'))], $token);
            if ($full['status'] !== 200) {
                return ['status' => $full['status'], 'body' => ['error' => self::problemMessage($full['body'])]];
            }
            foreach ($full['body']['results'] ?? [] as $result) {
                if (isset($result['work']['id'])) {
                    $fullWorks[$result['work']['id']] = $result['work'];
                }
            }
        }

        $records = [];
        foreach ($summaries as $summary) {
            $matched = $relation === 'creator'
                ? self::matchedContributor($fullWorks[$summary['id'] ?? ''] ?? $summary, $agentIds, $norafId)
                : null;
            $records[] = self::toRecord($summary, $matched);
        }
        $total = $data['total'] ?? count($records);
        self::debug($relation . ' works total=' . $total . ' pageResults=' . count($records) . ' queryType=' . ($data['queryType'] ?? ''));
        if ((int) $total === 0) {
            self::debug('works response ' . self::summarize($data));
        }
        $reachedEnd = ($data['endOfResults'] ?? null) === true
            || count($records) < self::PAGE_SIZE
            || $page * self::PAGE_SIZE >= $total;

        return ['status' => 200, 'body' => [
            'agentFound' => true,
            // BMDB's total counts matching manifestations, not works, so it is
            // only an upper bound. The page doesn't show it; use nextPage instead.
            'numberOfRecords' => $total,
            'records' => $records,
            'nextPage' => $reachedEnd ? null : $page + 1,
        ]];
    }

    /**
     * The agent's contribution to a work, with its roles on the work, its
     * expressions and their manifestations. A WorkSummary has no expressions,
     * so for one only the work's own contributors are searched.
     *
     * @param array<string, mixed> $work A full Work or a WorkSummary.
     * @param list<string> $agentIds
     * @return array{id: ?string, name: string, noraf: ?string, role: ?string}|null
     */
    private static function matchedContributor(array $work, array $agentIds, string $norafId): ?array
    {
        $contributors = $work['contributors'] ?? [];
        foreach ($work['expressions'] ?? [] as $expression) {
            array_push($contributors, ...($expression['contributors'] ?? []));
            foreach ($expression['manifestations'] ?? [] as $manifestation) {
                array_push($contributors, ...($manifestation['contributors'] ?? []));
            }
        }

        $matched = null;
        $roles = [];
        foreach ($contributors as $contributor) {
            $agent = $contributor['agent'] ?? [];
            $noraf = $agent['identifiers']['norafId'] ?? null;
            if (!in_array($agent['id'] ?? null, $agentIds, true) && $noraf !== $norafId) {
                continue;
            }
            $matched ??= [
                'id' => $agent['id'] ?? null,
                'name' => self::text($agent['name'] ?? null),
                'noraf' => $noraf,
            ];
            foreach ($contributor['roles'] ?? [] as $role) {
                if (!empty($role['code'])) {
                    $roles[ucfirst(str_replace('_', ' ', $role['code']))] = true;
                }
            }
        }
        if ($matched === null) {
            return null;
        }
        $matched['role'] = $roles === [] ? null : implode(', ', array_keys($roles));
        return $matched;
    }

    /**
     * Text from a plain string or from a language map such as
     * {"nb": "…", "nn": "…"}, preferring Bokmål.
     */
    private static function text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['nb'] ?? reset($value);
        }
        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $work A WorkSummary.
     * @param array<string, mixed>|null $matched From matchedContributor().
     * @return array<string, mixed>
     */
    private static function toRecord(array $work, ?array $matched): array
    {
        $creators = [];
        foreach ($work['contributors'] ?? [] as $contributor) {
            $agent = $contributor['agent'] ?? [];
            $role = $contributor['roles'][0] ?? null;
            $creators[] = [
                'id' => $agent['id'] ?? null,
                'name' => $agent['name'] ?? '',
                'noraf' => $agent['identifiers']['norafId'] ?? null,
                'role' => (is_array($role) && isset($role['code'])) ? ucfirst($role['code']) : null,
            ];
        }

        $title = $work['representation']['title'] ?? $work['workTitle'] ?? null;
        $formats = [];
        foreach ($work['formats'] ?? [] as $format) {
            $code = $format['expressionType']['code'] ?? '';
            if ($code !== '') {
                $formats[] = str_replace('_', ' ', $code);
            }
        }

        $id = (string) ($work['id'] ?? '');
        return [
            'id' => $id,
            'title' => self::displayTitle(is_array($title) ? $title : null),
            'year' => $work['workYear'] ?? null,
            'material_type' => implode(', ', $formats),
            'creators' => $creators,
            'matched_creator' => $matched,
            'url' => 'https://bmdb.no/nb/work/' . rawurlencode($id),
        ];
    }

    /**
     * @param array<string, mixed>|null $title
     */
    private static function displayTitle(?array $title): string
    {
        if ($title === null) {
            return '';
        }
        if (($title['titleType'] ?? '') === 'uniform_title_music') {
            $text = (string) ($title['form'] ?? '');
            if (!empty($title['instrumentation'])) {
                $text .= ' ' . $title['instrumentation'];
            }
            foreach (['serialNumber', 'opusNumber', 'thematicCatalogueNumber', 'part', 'key', 'arrangement'] as $key) {
                if (!empty($title[$key])) {
                    $text .= ', ' . $title[$key];
                }
            }
            return $text;
        }
        if (empty($title['mainTitle'])) {
            return (string) ($title['form'] ?? '');
        }
        $text = (string) $title['mainTitle'];
        if (!empty($title['subtitle'])) {
            $text .= ' : ' . $title['subtitle'];
        }
        if (!empty($title['partNumber'])) {
            $text .= '. ' . $title['partNumber'];
        }
        if (!empty($title['partTitle'])) {
            $text .= '. ' . $title['partTitle'];
        }
        return $text;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function getJson(string $path, array $query, string $token): array
    {
        $query['ui_language'] = 'nb'; // 'en' not yet supported as of 2026-12-07
        $url = self::HOST . '/cordata/v1/global' . $path . '?' . http_build_query($query);
        self::debug('GET ' . $url);
        $res = Requests::get($url, [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
        ], ['timeout' => 60]);
        self::debug('GET ' . $res->status_code . ' ' . $url);
        $body = json_decode($res->body, true);
        if ($res->status_code !== 200) {
            self::log('GET ' . $res->status_code . ' ' . $url . ' body ' . self::truncate($res->body));
        }
        return [
            'status' => $res->status_code,
            'body' => is_array($body) ? $body : [],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function problemMessage(array $body): string
    {
        if (!empty($body['detail'])) {
            return (string) $body['detail'];
        }
        if (!empty($body['title'])) {
            return (string) $body['title'];
        }
        return 'BMDB search failed';
    }

    private static function accessToken(): string
    {
        $clientId = getenv('BMDB_CORDATA_API_CLIENT_ID');
        $clientSecret = getenv('BMDB_CORDATA_API_CLIENT_SECRET');
        if (!is_string($clientId) || $clientId === '' || !is_string($clientSecret) || $clientSecret === '') {
            throw new RuntimeException('BMDB search is not configured', 503);
        }

        $cache = sys_get_temp_dir() . '/bsaut-bmdb-' . hash('sha256', $clientId) . '.json';
        if (is_file($cache)) {
            $cached = json_decode((string) file_get_contents($cache), true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 60 && !empty($cached['access_token'])) {
                self::debug('token cache hit');
                return (string) $cached['access_token'];
            }
        }

        self::debug('POST ' . self::TOKEN_URL . ' audience=' . self::AUDIENCE);
        $res = Requests::post(self::TOKEN_URL, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'audience' => self::AUDIENCE,
        ], ['timeout' => 30]);

        $body = json_decode($res->body, true);
        self::debug('POST ' . $res->status_code . ' ' . self::TOKEN_URL);
        if ($res->status_code !== 200 || !is_array($body) || empty($body['access_token'])) {
            self::log('POST ' . $res->status_code . ' ' . self::TOKEN_URL . ' body ' . self::truncate($res->body));
            throw new RuntimeException('Failed to fetch BMDB access token', 502);
        }

        $expiresIn = is_int($body['expires_in'] ?? null) ? $body['expires_in'] : 3600;
        file_put_contents($cache, json_encode([
            'access_token' => $body['access_token'],
            'expires_at' => time() + $expiresIn,
        ]));
        chmod($cache, 0600);

        return (string) $body['access_token'];
    }

    /**
     * Logged only when BMDB_DEBUG is set, as it is under devenv.
     */
    private static function debug(string $message): void
    {
        if (getenv('BMDB_DEBUG')) {
            self::log($message);
        }
    }

    private static function log(string $message): void
    {
        error_log('[bmdb] ' . $message);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function summarize(array $body): string
    {
        $summary = $body;
        unset($summary['results']);
        $summary['resultCount'] = isset($body['results']) && is_array($body['results']) ? count($body['results']) : 0;
        return self::truncate((string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function truncate(string $text): string
    {
        if (strlen($text) <= 2000) {
            return $text;
        }
        return substr($text, 0, 2000) . '…';
    }
}
