<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\GoogleFontsCssConnector;
use Raasaad\Resilience\GoogleFontsDiscoveryService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $options=[];
    foreach(array_slice($argv,1) as $argument) {
        if(!preg_match('/^--([a-z-]+)=(.*)$/D',$argument,$match)) {
            throw new InvalidArgumentException('Use --family, --weights, --italic and --display options.');
        }
        if(isset($options[$match[1]])) throw new InvalidArgumentException('Duplicate option.');
        $options[$match[1]]=$match[2];
    }
    $allowed=['family','weights','italic','display'];
    if(array_diff(array_keys($options),$allowed)!==[] || !isset($options['family'])) {
        throw new InvalidArgumentException('A family and only supported options are required.');
    }
    $weights=[400];
    if(isset($options['weights'])) {
        $parts=explode(',',$options['weights']);
        if(count($parts)>9) throw new InvalidArgumentException('At most nine font weights may be requested.');
        $weights=[];
        foreach($parts as $part) {
            if(!preg_match('/^[0-9]{3}$/D',$part)) throw new InvalidArgumentException('Weights must be comma-separated hundreds.');
            $weights[]=(int)$part;
        }
    }
    $italic=isset($options['italic']) && $options['italic']==='1';
    if(isset($options['italic']) && !in_array($options['italic'],['0','1'],true)) {
        throw new InvalidArgumentException('italic must be 0 or 1.');
    }
    $display=$options['display']??'swap';
    $db=App::connect()->database();
    $service=new GoogleFontsDiscoveryService($db,new GoogleFontsCssConnector(new SafeHttpFetcher()));
    $result=$service->discover($options['family'],$weights,$italic,$display);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch(Throwable $e) {
    error_log('RaaSaaD Google Fonts discovery: '.$e->getMessage());
    fwrite(STDERR,"Google Fonts discovery failed closed; no font binary was downloaded.\n");
    exit(1);
}
