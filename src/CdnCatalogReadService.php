<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;

final class CdnCatalogReadService
{
    private CdnProviderRegistry $providers;
    private const PUBLIC_DELIVERY_PROVIDERS=['cdnjs','npm','jsdelivr'];

    public function __construct(private PDO $db,?CdnProviderRegistry $providers=null)
    {
        $this->providers=$providers??new CdnProviderRegistry();
    }

    public function search(array $query,array $headers): array
    {
        if (!$this->cdnHost($headers)) { return $this->response(421,['error'=>'cdn_host_required']); }
        $term=is_string($query['q']??null)?trim($query['q']):'';
        $provider=is_string($query['provider']??null)?strtolower(trim($query['provider'])):'';
        $limit=filter_var($query['limit']??'50',FILTER_VALIDATE_INT);
        if (strlen($term)<2 || strlen($term)>120 || preg_match('/[\\x00-\\x1F\\x7F]/',$term) ||
            $limit===false || $limit<1 || $limit>100) {
            return $this->response(422,['error'=>'invalid_catalog_query']);
        }
        if ($provider!=='') {
            try { $this->providers->get($provider); } catch (\InvalidArgumentException) {
                return $this->response(422,['error'=>'unknown_provider']);
            }
            if (!in_array($provider,self::PUBLIC_DELIVERY_PROVIDERS,true)) {
                return $this->response(422,['error'=>'provider_delivery_not_implemented']);
            }
        }
        $where="a.provider_id IN ('cdnjs','npm','jsdelivr')
            AND a.state='available_verified' AND a.redistribution_status='approved'
            AND instr(lower(a.namespace||'/'||a.package_name),lower(:term))>0";
        $params=['term'=>$term];
        if ($provider!=='') { $where.=' AND a.provider_id=:provider'; $params['provider']=$provider; }
        $from=' FROM resilience_cdn_artifacts a
                JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id AND p.enabled=1
                WHERE '.$where;
        $count=$this->db->prepare('SELECT COUNT(*)'.$from);
        $count->execute($params);
        $total=(int)$count->fetchColumn();
        $stmt=$this->db->prepare(
            'SELECT a.id,a.provider_id,a.namespace,a.package_name,a.version,a.path,a.media_type,a.byte_size,
                    a.sri_sha256,a.sri_sha384,a.sri_sha512,a.license_id,a.attribution_text'.$from.'
             ORDER BY a.package_name ASC,a.version DESC,a.path ASC LIMIT :limit'
        );
        foreach ($params as $key=>$value) { $stmt->bindValue(':'.$key,$value,PDO::PARAM_STR); }
        $stmt->bindValue(':limit',$limit,PDO::PARAM_INT);
        $stmt->execute();
        $data=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data[]=[
                'provider'=>$row['provider_id'],'name'=>$row['namespace']!==''?$row['namespace'].'/'.$row['package_name']:$row['package_name'],
                'version'=>$row['version'],'path'=>$row['path'],
                'url'=>$this->deliveryUrl($row),'mediaType'=>$row['media_type'],'bytes'=>(int)$row['byte_size'],
                'sri'=>['sha256'=>$row['sri_sha256'],'sha384'=>$row['sri_sha384'],'sha512'=>$row['sri_sha512']],
                'license'=>$row['license_id'],'attribution'=>$row['attribution_text'],
            ];
        }
        return $this->response(200,['total'=>$total,'limit'=>$limit,'data'=>$data]);
    }

    public function status(array $headers): array
    {
        if (!$this->cdnHost($headers)) { return $this->response(421,['error'=>'cdn_host_required']); }
        $counts=$this->db->query(
            "SELECT
                SUM(CASE WHEN state='discovered' THEN 1 ELSE 0 END) AS discovered,
                SUM(CASE WHEN state='eligible_pending_ingestion' THEN 1 ELSE 0 END) AS eligible,
                SUM(CASE WHEN state='available_verified' AND redistribution_status='approved' THEN 1 ELSE 0 END) AS available,
                SUM(CASE WHEN state='quarantined' THEN 1 ELSE 0 END) AS quarantined,
                SUM(CASE WHEN state='denied_rights' OR redistribution_status IN ('denied','revoked') THEN 1 ELSE 0 END) AS rights_blocked,
                COALESCE(SUM(CASE WHEN state='available_verified' AND redistribution_status='approved' THEN byte_size ELSE 0 END),0) AS stored_bytes
             FROM resilience_cdn_artifacts"
        )->fetch(PDO::FETCH_ASSOC);
        $providers=$this->db->query('SELECT COUNT(*) AS configured,SUM(CASE WHEN enabled=1 THEN 1 ELSE 0 END) AS enabled FROM resilience_cdn_providers')->fetch(PDO::FETCH_ASSOC);
        return $this->response(200,[
            'status'=>'catalog_read_api_available',
            'measuredAt'=>gmdate('c'),
            'providers'=>['configured'=>(int)$providers['configured'],'enabled'=>(int)$providers['enabled']],
            'artifacts'=>[
                'discovered'=>(int)$counts['discovered'],'eligiblePendingIngestion'=>(int)$counts['eligible'],
                'availableVerified'=>(int)$counts['available'],'quarantined'=>(int)$counts['quarantined'],
                'rightsBlocked'=>(int)$counts['rights_blocked'],'storedBytes'=>(int)$counts['stored_bytes'],
            ],
            'coverage'=>null,
            'coverageNote'=>'Coverage percentages are withheld until an observed-dependency denominator is measured.',
        ]);
    }

    private function deliveryUrl(array $row): string
    {
        $provider=(string)$row['provider_id'];
        $package=(string)$row['package_name'];
        $namespace=(string)$row['namespace'];
        $version=(string)$row['version'];
        $path=implode('/',array_map('rawurlencode',explode('/',(string)$row['path'])));
        if ($provider==='cdnjs') {
            return 'https://cdn.raasaad.ir/cdnjs/'.rawurlencode($package).'/'.rawurlencode($version).'/'.$path;
        }
        $coordinate=$namespace!==''?$namespace.'/'.$package:$package;
        if ($provider==='jsdelivr') {
            return 'https://cdn.raasaad.ir/jsdelivr/npm/'.rawurlencode($coordinate).'@'.rawurlencode($version).'/'.$path;
        }
        if ($provider==='npm' && (string)$row['path']==='package.tgz') {
            return 'https://cdn.raasaad.ir/npm/'.rawurlencode($coordinate).'/-/'.rawurlencode($version).'.tgz';
        }
        return '';
    }

    private function cdnHost(array $headers): bool
    {
        foreach ($headers as $key=>$value) {
            if (strtolower((string)$key)==='host' && is_string($value)) {
                return strtolower(trim(explode(':',$value,2)[0]))==='cdn.raasaad.ir';
            }
        }
        return false;
    }

    private function response(int $status,array $body): array { return ['status'=>$status,'body'=>$body]; }
}
