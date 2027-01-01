<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

/** Strict-TLS OpenSearch bulk writer for the private library text index. */
final class OpenSearchLibraryTextIndexer
{
    private string $baseUrl;
    private string $index;
    private ?string $username;
    private ?string $password;
    private ?string $caFile;
    private int $timeout;
    private bool $indexReady = false;

    public function __construct(string $baseUrl, string $index, ?string $username = null, ?string $password = null, ?string $caFile = null, int $timeout = 20)
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') ||
            (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) ||
            !preg_match('/^[a-z0-9][a-z0-9_-]{0,180}$/D', $index) ||
            (($username === null) !== ($password === null) || ($username !== null && ($username === '' || $password === ''))) ||
            ($caFile === null || $caFile === '' || !is_file($caFile) || !is_readable($caFile)) ||
            $timeout < 2 || $timeout > 120 || !function_exists('curl_init')) {
            throw new RuntimeException('Invalid OpenSearch library indexer configuration.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->index = $index;
        $this->username = $username;
        $this->password = $password;
        $this->caFile = $caFile;
        $this->timeout = $timeout;
    }

    /**
     * @param list<array{id:string,file_id:string,source_path:string,ordinal:int,text:string,script_hint:string,content_sha256:string,extractor_version:string}> $documents
     * @return array<string,array{success:bool,error?:string}>
     */
    public function indexBatch(array $documents): array
    {
        if ($documents === [] || count($documents) > 250) {
            throw new RuntimeException('OpenSearch batch must contain between 1 and 250 documents.');
        }
        $this->ensureIndex();
        $body = '';
        foreach ($documents as $document) {
            if (!preg_match('/^[0-9a-f-]{36}$/iD', $document['id']) ||
                !preg_match('/^[a-f0-9]{64}$/D', $document['content_sha256']) ||
                strlen($document['text']) > 2097152) {
                throw new RuntimeException('OpenSearch library document failed local validation.');
            }
            $body .= json_encode(['index'=>['_index'=>$this->index,'_id'=>$document['id']]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            $body .= json_encode([
                'file_id'=>$document['file_id'],
                'source_path'=>$document['source_path'],
                'ordinal'=>$document['ordinal'],
                'text'=>$document['text'],
                'script_hint'=>$document['script_hint'],
                'content_sha256'=>$document['content_sha256'],
                'extractor_version'=>$document['extractor_version'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        $response = $this->request('POST', '/_bulk', $body, 'application/x-ndjson');
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['body']) ||
            !isset($response['body']['items']) || !is_array($response['body']['items']) ||
            count($response['body']['items']) !== count($documents)) {
            throw new RuntimeException('OpenSearch bulk request failed or returned an incomplete response.');
        }
        $results = [];
        foreach ($response['body']['items'] as $item) {
            $entry = $item['index'] ?? null;
            $id = is_array($entry) ? (string)($entry['_id'] ?? '') : '';
            $status = is_array($entry) ? (int)($entry['status'] ?? 0) : 0;
            if ($id === '') { throw new RuntimeException('OpenSearch bulk response omitted a document identity.'); }
            $results[$id] = $status >= 200 && $status < 300
                ? ['success'=>true]
                : ['success'=>false,'error'=>'OpenSearch item status ' . $status];
        }
        return $results;
    }

    /**
     * Return the indexed content digest for each requested stable document ID.
     * Missing documents map to null; transport or malformed bulk responses fail closed.
     *
     * @param list<string> $documentIds
     * @return array<string,string|null>
     */
    public function getDocumentDigests(array $documentIds): array
    {
        if(count($documentIds)>250){throw new RuntimeException('OpenSearch reconciliation batch exceeds 250 documents.');}
        if($documentIds===[]){return [];}
        foreach($documentIds as $id){
            if(!is_string($id) || !preg_match('/^[0-9a-f-]{36}$/iD',$id)){
                throw new RuntimeException('Invalid document identity in OpenSearch reconciliation batch.');
            }
        }
        $this->ensureIndex();
        $response=$this->request('POST','/'.rawurlencode($this->index).'/_mget',
            json_encode(['ids'=>array_values($documentIds)],JSON_THROW_ON_ERROR));
        if($response['status']<200 || $response['status']>=300 ||
            !is_array($response['body']) || !isset($response['body']['docs']) ||
            !is_array($response['body']['docs']) || count($response['body']['docs'])!==count($documentIds)){
            throw new RuntimeException('OpenSearch multi-get reconciliation response is incomplete.');
        }
        $result=[];
        foreach($response['body']['docs'] as $document){
            if(!is_array($document) || !is_string($document['_id'] ?? null) ||
                !in_array($document['_id'],$documentIds,true)){
                throw new RuntimeException('OpenSearch multi-get response contains an unknown document identity.');
            }
            $digest=null;
            if(($document['found'] ?? false)===true){
                $candidate=$document['_source']['content_sha256'] ?? null;
                if(!is_string($candidate) || !preg_match('/^[a-f0-9]{64}$/D',$candidate)){
                    throw new RuntimeException('An indexed library document has no valid content digest.');
                }
                $digest=$candidate;
            }
            $result[$document['_id']]=$digest;
        }
        foreach($documentIds as $id){if(!array_key_exists($id,$result)){throw new RuntimeException('OpenSearch multi-get omitted a requested document.');}}
        return $result;
    }

    /** Idempotent removal of a single library document from the private index. */
    public function deleteDocument(string $documentId): void
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $documentId)) {
            throw new RuntimeException('Invalid library document identity for deletion.');
        }
        $response = $this->request('DELETE', '/' . rawurlencode($this->index) . '/_doc/' . rawurlencode($documentId));
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return;
        }
        if ($response['status'] === 404) {
            return;
        }
        throw new RuntimeException('OpenSearch library document deletion failed with status ' . $response['status'] . '.');
    }

    private function ensureIndex(): void
    {
        if ($this->indexReady) { return; }
        $head = $this->request('HEAD', '/' . rawurlencode($this->index));
        if ($head['status'] === 200) {
            $this->indexReady = true;
            return;
        }
        if ($head['status'] !== 404) {
            throw new RuntimeException('OpenSearch index existence check failed with status ' . $head['status'] . '.');
        }
        $mapping = [
            'mappings'=>[
                'dynamic'=>'strict',
                'properties'=>[
                    'file_id'=>['type'=>'keyword'],
                    'source_path'=>['type'=>'keyword','ignore_above'=>1024],
                    'ordinal'=>['type'=>'integer'],
                    'text'=>['type'=>'text','analyzer'=>'standard'],
                    'script_hint'=>['type'=>'keyword'],
                    'content_sha256'=>['type'=>'keyword'],
                    'extractor_version'=>['type'=>'keyword'],
                ],
            ],
        ];
        $created = $this->request('PUT', '/' . rawurlencode($this->index), json_encode($mapping, JSON_THROW_ON_ERROR));
        if ($created['status'] >= 200 && $created['status'] < 300) {
            $this->indexReady = true;
            return;
        }
        // Concurrent first writers may race on index creation; verify the winner.
        if ($created['status'] === 400 && $this->request('HEAD', '/' . rawurlencode($this->index))['status'] === 200) {
            $this->indexReady = true;
            return;
        }
        throw new RuntimeException('OpenSearch index creation failed with status ' . $created['status'] . '.');
    }

    /** @return array{status:int,body:array<string,mixed>|null} */
    private function request(string $method, string $path, ?string $body = null, string $contentType = 'application/json'): array
    {
        $curl = curl_init($this->baseUrl . $path);
        if ($curl === false) { throw new RuntimeException('Cannot initialize OpenSearch HTTP client.'); }
        $headers = ['Accept: application/json'];
        if ($body !== null) { $headers[] = 'Content-Type: ' . $contentType; }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_NOBODY=>($method === 'HEAD'),
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_MAXREDIRS=>0,
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>$this->timeout,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        ]);
        if ($this->caFile !== null) { curl_setopt($curl, CURLOPT_CAINFO, $this->caFile); }
        if ($this->username !== null && $this->password !== null) {
            curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($curl, CURLOPT_USERPWD, $this->username . ':' . $this->password);
        }
        if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, $body); }
        $raw = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($raw === false) { throw new RuntimeException('OpenSearch transport failure: ' . $error); }
        $decoded = $raw === '' ? null : json_decode($raw, true);
        if ($raw !== '' && !is_array($decoded)) {
            throw new RuntimeException('OpenSearch returned invalid JSON.');
        }
        return ['status'=>$status,'body'=>$decoded];
    }
}
