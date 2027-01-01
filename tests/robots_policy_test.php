<?php

declare(strict_types=1);

use Raasaad\Resilience\RobotsPolicy;

function robotsPolicyTests(): void
{
    $policy = new RobotsPolicy(
        "User-agent: *\nDisallow: /private\nAllow: /private/public\n\nUser-agent: RaaSaaD\nDisallow: /admin\nAllow: /admin/public$\nCrawl-delay: 2.5\nRequest-rate: 3/20\n",
        'RaaSaaD-Crawler/1.0'
    );
    if (!$policy->allows('/private/public') || !$policy->allows('/private/secret')) {
        throw new RuntimeException('the specific user-agent group must override the wildcard group');
    }
    if (!$policy->allows('/admin/public') || $policy->allows('/admin/settings')) {
        throw new RuntimeException('specific user-agent group and end anchor must be respected');
    }
    if ($policy->allows('/admin/public/extra')) {
        throw new RuntimeException('end-anchored rule must not match an extended path');
    }
    if ($policy->crawlDelaySeconds() !== 2.5) {
        throw new RuntimeException('crawl-delay extension must be parsed');
    }
    if ($policy->requestRate() !== ['requests'=>3,'seconds'=>20]) {
        throw new RuntimeException('request-rate extension must be parsed');
    }

    $longest = new RobotsPolicy("User-agent: *\nDisallow: /private\nAllow: /private/public\n", 'OtherBot/2');
    if (!$longest->allows('/private/public') || $longest->allows('/private/secret')) {
        throw new RuntimeException('longest matching allow/disallow rule must win');
    }
    $wildcard = new RobotsPolicy("User-agent: *\nDisallow: /blocked*\n", 'OtherBot/2');
    if ($wildcard->allows('/blocked/child') || !$wildcard->allows('/public')) {
        throw new RuntimeException('wildcard rules must apply when no specific group matches');
    }
    $tie = new RobotsPolicy("User-agent: *\nDisallow: /same\nAllow: /same\n", 'Bot');
    if (!$tie->allows('/same')) {
        throw new RuntimeException('allow must win when equally specific rules tie');
    }
    $empty = new RobotsPolicy("User-agent: *\nDisallow:\n", 'Bot');
    if (!$empty->allows('/anything')) {
        throw new RuntimeException('empty disallow directive must not block a path');
    }
    if ($empty->allows('https://example.com/') || $empty->allows('//example.com/path')) {
        throw new RuntimeException('absolute and protocol-relative paths must fail closed');
    }
}
