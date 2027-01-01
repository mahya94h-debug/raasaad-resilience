<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class CdnMigrationPlanService
{
    public function build(array $report): array
    {
        if(($report['reportVersion']??null)!==1||!is_array($report['dependencies']??null)||
            !array_is_list($report['dependencies'])||count($report['dependencies'])>50000) {
            throw new RuntimeException('Unsupported or invalid offline CDN audit report.');
        }
        $cdnjs=[];$npm=[];$fonts=[];$unresolved=0;
        foreach($report['dependencies'] as $dependency) {
            if(!is_array($dependency)||!is_string($dependency['provider']??null)||
                !is_string($dependency['status']??null)) {
                throw new RuntimeException('Offline audit report contains an invalid dependency entry.');
            }
            $provider=$dependency['provider'];
            $request=$dependency['availabilityRequest']??null;
            if($provider==='cdnjs'&&$dependency['status']==='candidate_not_verified'&&is_array($request)) {
                if(($request['provider']??null)!=='cdnjs'||!$this->validPackage($request['package']??null)||
                    !$this->validVersion($request['version']??null)||!$this->validPath($request['path']??null)) {
                    throw new RuntimeException('Offline audit report contains an invalid cdnjs availability coordinate.');
                }
                $cdnjs[$this->key($request)]=$request;
                continue;
            }
            if(in_array($provider,['jsdelivr','unpkg'],true)&&$dependency['status']==='candidate_not_verified'&&is_array($request)) {
                if(!$this->validPackage($request['package']??null)||!$this->validVersion($request['version']??null)||
                    !$this->validPath($request['path']??null)) {
                    throw new RuntimeException('Offline audit report contains an invalid npm availability coordinate.');
                }
                $npm[$this->key($request)]=$request;
                continue;
            }
            if($provider==='google-fonts'&&$dependency['status']==='requires_availability_check'&&is_array($request)) {
                $family=$request['family']??null;
                if(!is_string($family)||strlen($family)<2||strlen($family)>160||
                    preg_match('/[\\x00-\\x1F\\x7F]/',$family)) {
                    throw new RuntimeException('Offline audit report contains an invalid Google Fonts family.');
                }
                $fonts[$family]=['family'=>$family];
                continue;
            }
            $unresolved++;
        }
        $cdnjsItems=array_values($cdnjs);$npmItems=array_values($npm);$fontItems=array_values($fonts);
        return [
            'planVersion'=>1,
            'generatedAt'=>gmdate('c'),
            'sourceReportGeneratedAt'=>is_string($report['generatedAt']??null)?$report['generatedAt']:null,
            'requests'=>[
                'cdnjs'=>[
                    'method'=>'POST','endpoint'=>'https://cdn.raasaad.ir/v1/cdn/availability',
                    'body'=>['artifacts'=>$cdnjsItems],
                ],
                'npm'=>[
                    'method'=>'POST','endpoint'=>'https://cdn.raasaad.ir/v1/cdn/npm/files/availability',
                    'body'=>['files'=>$npmItems],
                ],
                'googleFonts'=>array_map(static fn(array $item):array=>[
                    'method'=>'GET',
                    'endpoint'=>'https://cdn.raasaad.ir/v1/cdn/fonts/google/availability?family='.rawurlencode($item['family']),
                    'family'=>$item['family'],
                ],$fontItems),
            ],
            'summary'=>[
                'cdnjsFiles'=>count($cdnjsItems),
                'npmFiles'=>count($npmItems),
                'googleFontFamilies'=>count($fontItems),
                'unresolvedOrManualReview'=> $unresolved,
                'automaticRewrites'=>0,
                'networkRequests'=>0,
            ],
            'instructions'=>[
                'Submit each non-empty POST body to its endpoint.',
                'Use only returned entries where available=true; for Google Fonts require faces.complete=true and a non-null stylesheetUrl.',
                'A candidate mapping is not proof of availability or redistribution rights.',
                'This plan does not contact the network or modify site files.',
            ],
        ];
    }

    private function key(array $value): string
    {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }

    private function validPackage(mixed $value): bool
    {
        if(!is_string($value)||$value===''||strlen($value)>214) return false;
        $segment='[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^'.$segment.'$#D',$value)||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$value));
    }

    private function validVersion(mixed $value): bool
    {
        return is_string($value)&&strlen($value)<=160&&(bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $value
        );
    }

    private function validPath(mixed $value): bool
    {
        if(!is_string($value)||$value===''||strlen($value)>1024||str_starts_with($value,'/')||
            str_ends_with($value,'/')||preg_match('/%(?:2f|5c|00)/i',$value)) return false;
        $parts=explode('/',$value);
        if(count($parts)>32) return false;
        foreach($parts as $part) {
            $decoded=rawurldecode($part);
            if($decoded===''||$decoded==='.'||$decoded==='..'||str_contains($decoded,'/')||
                str_contains($decoded,'\\')||preg_match('/[\\x00-\\x20\\x7F?#]/',$decoded)) return false;
        }
        return true;
    }
}
