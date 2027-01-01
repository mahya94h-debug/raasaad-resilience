<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnMigrationPlanService;

function cdnMigrationPlanTests(): void
{
    $report=[
        'reportVersion'=>1,'generatedAt'=>'2027-01-02T00:00:00Z',
        'dependencies'=>[
            ['provider'=>'cdnjs','status'=>'candidate_not_verified','availabilityRequest'=>[
                'provider'=>'cdnjs','package'=>'jquery','version'=>'3.7.1','path'=>'jquery.min.js',
            ]],
            ['provider'=>'cdnjs','status'=>'candidate_not_verified','availabilityRequest'=>[
                'provider'=>'cdnjs','package'=>'jquery','version'=>'3.7.1','path'=>'jquery.min.js',
            ]],
            ['provider'=>'jsdelivr','status'=>'candidate_not_verified','availabilityRequest'=>[
                'package'=>'@scope/widget','version'=>'1.2.3','path'=>'dist/index.js',
            ]],
            ['provider'=>'unpkg','status'=>'candidate_not_verified','availabilityRequest'=>[
                'package'=>'@scope/widget','version'=>'1.2.3','path'=>'dist/index.js',
            ]],
            ['provider'=>'google-fonts','status'=>'requires_availability_check','availabilityRequest'=>['family'=>'Roboto']],
            ['provider'=>'google-fonts','status'=>'needs_google_fonts_context'],
            ['provider'=>'jsdelivr','status'=>'unpinned_version'],
        ],
    ];
    $plan=(new CdnMigrationPlanService())->build($report);
    if($plan['summary']['cdnjsFiles']!==1||$plan['summary']['npmFiles']!==1||
        $plan['summary']['googleFontFamilies']!==1||$plan['summary']['unresolvedOrManualReview']!==2||
        $plan['summary']['automaticRewrites']!==0||$plan['summary']['networkRequests']!==0) {
        throw new RuntimeException('migration plan must deduplicate exact coordinates and retain unresolved/manual-review counts.');
    }
    if($plan['requests']['cdnjs']['endpoint']!=='https://cdn.raasaad.ir/v1/cdn/availability'||
        $plan['requests']['cdnjs']['body']['artifacts'][0]['path']!=='jquery.min.js'||
        $plan['requests']['npm']['endpoint']!=='https://cdn.raasaad.ir/v1/cdn/npm/files/availability'||
        $plan['requests']['npm']['body']['files'][0]['package']!=='@scope/widget'||
        !str_contains($plan['requests']['googleFonts'][0]['endpoint'],'family=Roboto')) {
        throw new RuntimeException('migration plan must produce exact provider-specific availability requests.');
    }
    $unsafe=$report;
    $unsafe['dependencies'][0]['availabilityRequest']['path']='../private.js';
    $rejected=false;
    try {(new CdnMigrationPlanService())->build($unsafe);}
    catch(RuntimeException) {$rejected=true;}
    if(!$rejected) throw new RuntimeException('migration plan must reject unsafe coordinates in a supplied audit report.');
}
