<?php

declare(strict_types=1);

use Raasaad\Resilience\GoogleFontsCssConnector;
use Raasaad\Resilience\GoogleFontsDiscoveryService;
use Raasaad\Resilience\SafeHttpFetcher;

function googleFontsDiscoveryServiceTests(PDO $pdo): void
{
    $enabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='google-fonts'");
    $css=static function(string $firstUrl):string {
        return "/* latin */\n".
            "@font-face { font-family: 'Roboto'; font-style: normal; font-weight: 400; font-display: swap; ".
            "src: url(".$firstUrl.") format('woff2'); unicode-range: U+0000-00FF; }\n".
            "@font-face { font-family: 'Roboto'; font-style: normal; font-weight: 700; font-display: swap; ".
            "src: url(https://fonts.gstatic.com/s/roboto/v30/Roboto-Bold.woff2) format('woff2'); unicode-range: U+0000-00FF; }";
    };
    $calls=0;
    $body=$css('https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2');
    $makeService=static function(string $cssBody) use (&$calls):GoogleFontsDiscoveryService {
        $fetcher=new SafeHttpFetcher(
            static fn(string $host):array=>['1.1.1.1'],
            static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$cssBody):array {
                $calls++;
                return ['status'=>200,'headers'=>['content-type'=>'text/css'],'body'=>$cssBody];
            }
        );
        return new GoogleFontsDiscoveryService($GLOBALS['pdo']??throw new RuntimeException('test database unavailable'),
            new GoogleFontsCssConnector($fetcher));
    };
    $service=new GoogleFontsDiscoveryService($pdo,new GoogleFontsCssConnector(new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$body):array {
            $calls++;
            return ['status'=>200,'headers'=>['content-type'=>'text/css'],'body'=>$body];
        }
    )));
    $result=$service->discover('Roboto',[400,700],false,'swap');
    if($result['status']!=='ok' || $result['assets_created']!==2 || $result['assets_seen']!==2 ||
        !preg_match('/^[a-f0-9]{64}$/D',(string)$result['css_sha256'])) {
        throw new RuntimeException('explicit Google Fonts discovery must create two versioned WOFF2 candidates.');
    }
    $rows=$pdo->query("SELECT version,path,source_uri,state,redistribution_status,license_id,license_evidence_uri
        FROM resilience_cdn_artifacts WHERE provider_id='google-fonts' AND package_name='Roboto' ORDER BY path")->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==2 || $rows[0]['version']!=='v30' || $rows[0]['state']!=='discovered' ||
        $rows[0]['redistribution_status']!=='pending' || $rows[0]['license_id']!==null ||
        $rows[0]['license_evidence_uri']!==null) {
        throw new RuntimeException('Google Fonts WOFF2 candidates must remain version-pinned and rights-pending.');
    }
    $snapshot=$pdo->prepare("SELECT family_name,css_bytes,metadata_json FROM resilience_google_fonts_snapshots WHERE css_sha256=:sha");
    $snapshot->execute(['sha'=>$result['css_sha256']]);
    $saved=$snapshot->fetch(PDO::FETCH_ASSOC);
    if(!$saved || $saved['family_name']!=='Roboto' || (int)$saved['css_bytes']!==strlen($body)) {
        throw new RuntimeException('Google Fonts CSS metadata snapshot must be durably stored.');
    }
    $again=$service->discover('Roboto',[400,700],false,'swap');
    if($again['assets_created']!==0 || $again['conflicts']!==0) {
        throw new RuntimeException('repeating an unchanged Google Fonts request must be idempotent.');
    }

    $changedCss=$css('https://fonts.gstatic.com/s/roboto/v30/alternate/Roboto-Regular.woff2');
    $changedService=new GoogleFontsDiscoveryService($pdo,new GoogleFontsCssConnector(new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static fn(string $host,string $path,string $ip,int $maxBytes,array $headers=[]):array=>[
            'status'=>200,'headers'=>['content-type'=>'text/css'],'body'=>$changedCss,
        ]
    )));
    $conflict=$changedService->discover('Roboto',[400,700],false,'swap');
    if($conflict['conflicts']!==1) {
        throw new RuntimeException('a changed upstream font URI for the same immutable family/version/file coordinate must be detected.');
    }
    $state=$pdo->prepare("SELECT state FROM resilience_cdn_artifacts WHERE provider_id='google-fonts'
        AND package_name='Roboto' AND path='Roboto-Regular.woff2'");
    $state->execute();
    if($state->fetchColumn()!=='quarantined') {
        throw new RuntimeException('pending Google Fonts source mutation must quarantine the existing candidate.');
    }

    $callsBefore=$calls;
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='google-fonts'");
    $disabled=$service->discover('Roboto',[400],false,'swap');
    if($disabled['status']!=='disabled' || $calls!==$callsBefore) {
        throw new RuntimeException('disabled Google Fonts provider must not make network requests.');
    }

    $ids=$pdo->query("SELECT id FROM resilience_cdn_artifacts WHERE provider_id='google-fonts' AND package_name='Roboto'")
        ->fetchAll(PDO::FETCH_COLUMN);
    if($ids!==[]) {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN (".$marks.")")->execute($ids);
        $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id IN (".$marks.")")->execute($ids);
    }
    $pdo->exec("DELETE FROM resilience_google_fonts_snapshots WHERE family_name='Roboto'");
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$enabled]);
}
