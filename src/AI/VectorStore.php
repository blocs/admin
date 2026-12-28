<?php

namespace Blocs\AI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenAI\Laravel\Facades\OpenAI;

class VectorStore
{
    /**
     * デフォルトの検索結果数
     */
    private const DEFAULT_DOCS_LIMIT = 5;

    /**
     * 距離計算方法
     */
    private const DISTANCE_METHOD = 'Cosine';

    /**
     * 埋め込むテキストの種別: 検索語（similar() の検索語・質問文）
     */
    public const EMBED_AS_QUERY = 'query';

    /**
     * 埋め込むテキストの種別: 検索される文書（upsert() / upsertMany() の投入内容）
     */
    public const EMBED_AS_DOCUMENT = 'document';

    /**
     * @var array<string, bool>
     */
    private static array $collections = [];

    /**
     * ドキュメントを取得
     *
     * @param  array<string>|string  $docIds
     * @return array<string, mixed>|array<int, array<string, mixed>>
     */
    public static function get(string $collectionName, array|string $docIds): array
    {
        self::ensureCollection($collectionName);

        $normalizedDocIds = self::normalizeDocIds($docIds);

        $response = self::makeRequest('post', "/collections/{$collectionName}/points", [
            'ids' => $normalizedDocIds,
            'with_payload' => true,
            'with_vectors' => false,
        ]);

        if (! $response) {
            return [];
        }

        $payloads = self::extractPayloads($response);

        return is_array($docIds) ? $payloads : ($payloads[0] ?? []);
    }

    /**
     * ドキュメントを追加または更新
     *
     * @param  array<string, mixed>|string|null  $embeddingSource  省略時は $payload を埋め込み元にする
     */
    public static function upsert(
        string $collectionName,
        string $docId,
        array $payload,
        array|string|null $embeddingSource = null
    ): bool {
        return self::upsertMany($collectionName, [[
            'doc_id' => $docId,
            'payload' => $payload,
            'embedding_source' => $embeddingSource,
        ]]);
    }

    /**
     * 複数ドキュメントをバッチで追加または更新する。
     *
     * 埋め込み API と Qdrant PUT を config('qdrant.embedding_batch_size', 64) 件ずつ
     * 1 回にまとめる。バッチ境界をまたいだ原子性はない（先行バッチが成功・後続バッチが
     * 失敗した場合、先行分は Qdrant に永続化されたまま false を返す）。
     *
     * @param  array<int, array{
     *     doc_id: string,
     *     payload: array<string, mixed>,
     *     embedding_source?: array<string, mixed>|string|null
     * }>  $items
     */
    public static function upsertMany(string $collectionName, array $items): bool
    {
        if ($items === []) {
            return true;
        }

        self::ensureCollection($collectionName);

        $batchSize = (int) config('qdrant.embedding_batch_size', 64);
        if ($batchSize < 1) {
            $batchSize = 64;
        }

        foreach (array_chunk($items, $batchSize) as $batch) {
            $texts = [];
            foreach ($batch as $item) {
                $dataForEmbedding = $item['embedding_source'] ?? $item['payload'];
                $texts[] = self::toEmbeddingText($dataForEmbedding);
            }

            $vectors = self::getEmbeddings($texts, self::EMBED_AS_DOCUMENT);

            $points = [];
            foreach (array_values($batch) as $i => $item) {
                $points[] = [
                    'id' => self::hashDocId($item['doc_id']),
                    'payload' => $item['payload'],
                    'vector' => $vectors[$i],
                ];
            }

            $response = self::makeRequest('put', "/collections/{$collectionName}/points", [
                'points' => $points,
            ]);

            if ($response === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * コレクション内のドキュメント数を取得
     */
    public static function count(string $collectionName): int
    {
        self::ensureCollection($collectionName);

        $response = self::makeRequest('post', "/collections/{$collectionName}/points/count", [
            'exact' => true,
        ]);

        if (! $response) {
            return 0;
        }

        return $response['result']['count'] ?? 0;
    }

    /**
     * コレクション内の全てのIDを取得
     *
     * 途中で取得に失敗したときは例外を投げる。一部だけの一覧を返すと、
     * 呼び出し側が「存在しない」と判断して誤って削除や再登録をしてしまうため。
     *
     * @param  array<string, mixed>|null  $filter
     * @return array<string>
     *
     * @throws \RuntimeException
     */
    public static function getAllIds(string $collectionName, ?array $filter = null): array
    {
        self::ensureCollection($collectionName);

        $allIds = [];
        $offset = null;
        $limit = 100;

        do {
            $requestData = [
                'limit' => $limit,
                'with_payload' => false,
                'with_vectors' => false,
            ];

            if ($offset !== null) {
                $requestData['offset'] = $offset;
            }

            if ($filter !== null) {
                $requestData['filter'] = $filter;
            }

            $response = self::makeRequest('post', "/collections/{$collectionName}/points/scroll", $requestData);

            if ($response === null) {
                throw new \RuntimeException("Failed to list point ids of collection: {$collectionName}");
            }

            if (! isset($response['result']['points'])) {
                break;
            }

            foreach ($response['result']['points'] as $point) {
                if (isset($point['id'])) {
                    $allIds[] = (string) $point['id'];
                }
            }

            $offset = $response['result']['next_page_offset'] ?? null;
        } while ($offset !== null);

        return $allIds;
    }

    /**
     * ドキュメントを削除
     *
     * ID が空のときは何もしない。差分計算の結果が空だった場合などに、
     * コレクションごと消してしまわないようにするため。
     * コレクション自体を削除するときは deleteCollection() を使う。
     *
     * @param  array<string>|string  $docIds
     */
    public static function delete(string $collectionName, array|string $docIds = []): void
    {
        if ($docIds === [] || $docIds === '') {
            return;
        }

        self::ensureCollection($collectionName);
        $normalizedDocIds = self::normalizeDocIds($docIds);

        self::makeRequest('post', "/collections/{$collectionName}/points/delete", [
            'points' => $normalizedDocIds,
        ]);
    }

    /**
     * 類似ドキュメントを検索
     *
     * 同じ検索語で複数のコレクションを検索するときは、embed() で得たベクトルを $embedding に渡すと、
     * 埋め込み API の呼び出しを 1 回で済ませられる（$embedding を渡したときは $dataForEmbedding を使わない）。
     *
     * @param  array<string, mixed>|string  $dataForEmbedding
     * @param  array<int, float>|null  $embedding  embed() で得た埋め込みベクトル
     * @return array<int, array<string, mixed>> payload に `similarity_score` と `point_id`（Qdrant のポイント ID）を足した行
     */
    public static function similar(
        string $collectionName,
        array|string $dataForEmbedding,
        int $docsLimit = self::DEFAULT_DOCS_LIMIT,
        ?float $scoreThreshold = null,
        ?array $filter = null,
        ?array $embedding = null
    ): array {
        self::ensureCollection($collectionName);

        $embedding ??= self::embed($dataForEmbedding);

        $query = [
            'query' => $embedding,
            'limit' => $docsLimit,
            'with_payload' => true,
            'with_vectors' => false,
        ];
        isset($scoreThreshold) && $query['score_threshold'] = $scoreThreshold;
        isset($filter) && $query['filter'] = $filter;

        $response = self::makeRequest('post', "/collections/{$collectionName}/points/query", $query);

        if (! $response) {
            return [];
        }

        return self::extractSimilarResults($response);
    }

    /**
     * コレクションからランダムにドキュメントを取得
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sample(string $collectionName, int $limit = self::DEFAULT_DOCS_LIMIT, ?array $filter = null): array
    {
        self::ensureCollection($collectionName);

        $query = [
            'query' => ['sample' => 'random'],
            'limit' => $limit,
            'with_payload' => true,
            'with_vectors' => false,
        ];
        isset($filter) && $query['filter'] = $filter;

        $response = self::makeRequest('post', "/collections/{$collectionName}/points/query", $query);

        if (! $response || ! isset($response['result']['points'])) {
            return [];
        }

        $payloads = [];
        foreach ($response['result']['points'] as $point) {
            if (isset($point['payload']) && is_array($point['payload'])) {
                $payloads[] = $point['payload'];
            }
        }

        return $payloads;
    }

    /**
     * API URLを生成
     */
    private static function getApiUrl(string $path): string
    {
        $host = config('qdrant.host', 'http://localhost');
        $port = config('qdrant.port', 6333);
        $baseUrl = rtrim($host, '/').':'.$port;

        return $baseUrl.$path;
    }

    /**
     * HTTPリクエストを実行
     * Qdrant Cloud 用 API キーが設定されている場合のみ api-key ヘッダーを付与する。
     *
     * @param  'get'|'post'|'put'|'delete'  $method
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function makeRequest(string $method, string $path, array $data = []): ?array
    {
        $response = self::sendRequest($method, $path, $data);

        if (! $response->successful()) {
            // 失敗は null で返すため、「0件」と区別できるようログに残す
            Log::warning('Qdrant request failed', [
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->json();
    }

    /**
     * @param  'get'|'post'|'put'|'delete'  $method
     * @param  array<string, mixed>  $data
     */
    private static function sendRequest(string $method, string $path, array $data = []): Response
    {
        $url = self::getApiUrl($path);
        $http = self::httpClient();

        return match ($method) {
            'get' => $http->get($url),
            'post' => $http->post($url, $data),
            'put' => $http->put($url, $data),
            'delete' => $http->delete($url),
            default => throw new \InvalidArgumentException("Unsupported HTTP method: {$method}"),
        };
    }

    /**
     * API キーが設定されている場合に api-key ヘッダーを付与した HTTP クライアントを返す
     */
    private static function httpClient(): PendingRequest
    {
        $request = Http::timeout(30);
        $apiKey = config('qdrant.api_key');

        if ($apiKey !== null && $apiKey !== '') {
            $request = $request->withHeaders(['api-key' => $apiKey]);
        }

        return $request;
    }

    /**
     * コレクションの存在確認と作成
     */
    private static function ensureCollection(string $collectionName): void
    {
        if (isset(self::$collections[$collectionName])) {
            return;
        }

        $collectionResponse = self::sendRequest('get', "/collections/{$collectionName}");

        // 確認できなかったとき（未作成・一時的な失敗・中身が空）は作成を試みる
        // 既に存在していた場合や作成に失敗した場合の扱いは createCollection() に任せる
        if (! $collectionResponse->successful() || ! $collectionResponse->json()) {
            self::createCollection($collectionName);
        }

        self::$collections[$collectionName] = true;
    }

    /**
     * コレクションを作成
     *
     * 複数ワーカーが同時に「未作成」を見て PUT すると、後続は 409 等で失敗する。
     * その場合は GET で存在確認し、既に作成済みなら成功扱いとする。
     */
    private static function createCollection(string $collectionName): void
    {
        $vectorSize = (int) config('qdrant.vector_size');
        if ($vectorSize < 1) {
            throw new \InvalidArgumentException(
                "config('qdrant.vector_size') must be a positive integer matching the embedding dimensions."
            );
        }

        $response = self::makeRequest('put', "/collections/{$collectionName}", [
            'vectors' => [
                'size' => $vectorSize,
                'distance' => self::DISTANCE_METHOD,
            ],
        ]);

        if ($response) {
            return;
        }

        // 競合・作成直後の可視遅延に備え、短く再確認する。
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                usleep(50_000 * $attempt);
            }

            if (self::makeRequest('get', "/collections/{$collectionName}")) {
                return;
            }
        }

        throw new \RuntimeException("Failed to create collection: {$collectionName}");
    }

    /**
     * コレクションを削除
     */
    public static function deleteCollection(string $collectionName): void
    {
        self::makeRequest('delete', "/collections/{$collectionName}");
        unset(self::$collections[$collectionName]);
    }

    /**
     * 複数テキストから埋め込みベクトルを一括取得
     *
     * 検索語と文書で先頭に付ける目印が決まっている埋め込みモデル（Ruri の「検索クエリ: 」
     * 「検索文書: 」、E5 の「query: 」「passage: 」など）のために、種別ごとの目印
     * config('qdrant.embedding_query_prefix') / config('qdrant.embedding_document_prefix') を
     * 埋め込み API へ送る直前に付ける。目印はベクトルにだけ効き、ポイント ID や payload には入らない。
     * 未設定（既定）なら何も付けない。
     *
     * @param  array<int, string>  $texts
     * @param  self::EMBED_AS_*  $kind
     * @return array<int, array<float>> 入力と同じ順序・同じインデックス
     */
    private static function getEmbeddings(array $texts, string $kind): array
    {
        if ($texts === []) {
            return [];
        }

        $prefix = (string) config(
            $kind === self::EMBED_AS_DOCUMENT ? 'qdrant.embedding_document_prefix' : 'qdrant.embedding_query_prefix'
        );
        if ($prefix !== '') {
            $texts = array_map(static fn (string $text): string => $prefix.$text, $texts);
        }

        $embeddingModel = config('qdrant.embedding_model');
        $baseUri = config('qdrant.embedding_base_uri');

        if ($baseUri !== null && $baseUri !== '') {
            $url = rtrim($baseUri, '/').'/v1/embeddings';
            $http = Http::timeout(30);
            $apiKey = config('qdrant.embedding_api_key');
            if ($apiKey !== null && $apiKey !== '') {
                $http = $http->withToken($apiKey);
            }
            $response = $http->post($url, [
                'model' => $embeddingModel,
                'input' => $texts,
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Embedding API request failed: '.$response->status());
            }

            $data = $response->json('data');

            return is_array($data) ? self::sortEmbeddingsByIndex($data) : [];
        }

        $response = OpenAI::embeddings()->create([
            'model' => $embeddingModel,
            'input' => $texts,
        ]);

        $embeddings = [];
        foreach ($response->embeddings as $embedding) {
            $embeddings[$embedding->index] = $embedding->embedding;
        }
        ksort($embeddings);

        return array_values($embeddings);
    }

    /**
     * 埋め込み API レスポンスの data[] を index 順に並べ替えてベクトル配列を返す。
     * index が欠落している場合は配列順を維持する（OpenAI 互換実装への保険）。
     *
     * @param  array<int, array<string, mixed>>  $data
     * @return array<int, array<float>>
     */
    private static function sortEmbeddingsByIndex(array $data): array
    {
        $hasIndex = true;
        foreach ($data as $row) {
            if (! isset($row['index'])) {
                $hasIndex = false;
                break;
            }
        }

        if ($hasIndex) {
            usort($data, fn ($a, $b) => $a['index'] <=> $b['index']);
        }

        $vectors = [];
        foreach ($data as $row) {
            $embedding = $row['embedding'] ?? null;
            $vectors[] = is_array($embedding) ? $embedding : [];
        }

        return $vectors;
    }

    /**
     * データから埋め込みベクトルを取得（similar() の $embedding に渡せる）
     *
     * 既定では検索語として埋め込む。文書として埋め込むときは $kind に EMBED_AS_DOCUMENT を渡す
     * （種別で目印が変わる。getEmbeddings() を参照）。
     *
     * @param  array<string, mixed>|string  $dataForEmbedding
     * @param  self::EMBED_AS_*  $kind
     * @return array<int, float>
     */
    public static function embed(array|string $dataForEmbedding, string $kind = self::EMBED_AS_QUERY): array
    {
        return self::getEmbeddings([self::toEmbeddingText($dataForEmbedding)], $kind)[0] ?? [];
    }

    /**
     * 埋め込み元データをテキストに変換する（API 呼び出しはしない）。
     *
     * @param  array<string, mixed>|string  $dataForEmbedding
     */
    private static function toEmbeddingText(array|string $dataForEmbedding): string
    {
        return is_array($dataForEmbedding)
            ? json_encode($dataForEmbedding, JSON_UNESCAPED_UNICODE)
            : $dataForEmbedding;
    }

    /**
     * ドキュメントIDを正規化（配列に変換してハッシュ化）
     *
     * @param  array<string>|string  $docIds
     * @return array<string>
     */
    private static function normalizeDocIds(array|string $docIds): array
    {
        $ids = is_array($docIds) ? $docIds : [$docIds];

        return array_map([self::class, 'hashDocId'], $ids);
    }

    /**
     * ドキュメントIDをハッシュ化
     */
    private static function hashDocId(string $docId): string
    {
        // すでにハッシュ化されている場合はそのまま返す（MD5は32文字の16進数）
        $hexDigits = str_replace('-', '', $docId);
        if (strlen($hexDigits) === 32 && ctype_xdigit($hexDigits)) {
            return $docId;
        }

        return md5($docId);
    }

    /**
     * レスポンスからペイロードを抽出
     *
     * @param  array<string, mixed>  $response
     * @return array<int, array<string, mixed>>
     */
    private static function extractPayloads(array $response): array
    {
        if (! isset($response['result']) || ! is_array($response['result'])) {
            return [];
        }

        $payloads = [];
        foreach ($response['result'] as $point) {
            if (isset($point['payload']) && is_array($point['payload'])) {
                $payloads[] = $point['payload'];
            }
        }

        return $payloads;
    }

    /**
     * 類似検索結果を抽出
     *
     * @param  array<string, mixed>  $response
     * @return array<int, array<string, mixed>>
     */
    private static function extractSimilarResults(array $response): array
    {
        if (! isset($response['result']['points']) || ! is_array($response['result']['points'])) {
            return [];
        }

        $results = [];
        foreach ($response['result']['points'] as $point) {
            if (! isset($point['payload'], $point['score']) || ! is_array($point['payload'])) {
                continue;
            }

            $content = $point['payload'];
            $content['similarity_score'] = $point['score'];
            if (isset($point['id'])) {
                $content['point_id'] = (string) $point['id'];
            }
            $results[] = $content;
        }

        return $results;
    }
}
