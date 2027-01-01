<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

final class RobotsPolicy
{
    private array $groups = [];
    private array $rules = [];
    private ?float $crawlDelay = null;
    private ?array $requestRate = null;

    public function __construct(string $robotsTxt, string $userAgent)
    {
        $agent = strtolower(trim($userAgent));
        if ($agent === '' || strlen($agent) > 256 || preg_match('/[\x00-\x20]/', $agent)) {
            throw new \InvalidArgumentException('A valid crawler user-agent token is required.');
        }
        $this->groups = $this->parseGroups($robotsTxt);
        $this->selectGroups($agent);
    }

    public function allows(string $pathAndQuery): bool
    {
        if ($pathAndQuery === '' || strlen($pathAndQuery) > 2048 || $pathAndQuery[0] !== '/' ||
            preg_match('/[\x00-\x20\x7F]/', $pathAndQuery) || str_starts_with($pathAndQuery, '//')) {
            return false;
        }
        $bestLength = -1;
        $bestAllow = true;
        foreach ($this->rules as $rule) {
            if (!$this->matches($rule['pattern'], $pathAndQuery)) {
                continue;
            }
            $length = strlen(rtrim($rule['pattern'], '$'));
            if ($length > $bestLength || ($length === $bestLength && $rule['type'] === 'allow')) {
                $bestLength = $length;
                $bestAllow = $rule['type'] === 'allow';
            }
        }
        return $bestLength < 0 || $bestAllow;
    }

    public function crawlDelaySeconds(): ?float
    {
        return $this->crawlDelay;
    }

    public function requestRate(): ?array
    {
        return $this->requestRate;
    }

    private function parseGroups(string $body): array
    {
        $groups = [];
        $current = null;
        $hasRule = false;
        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if ($line === '') {
                if ($current !== null && $hasRule) {
                    $groups[] = $current;
                    $current = null;
                    $hasRule = false;
                }
                continue;
            }
            $separator = strpos($line, ':');
            if ($separator === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $separator)));
            $value = trim(substr($line, $separator + 1));
            if ($name === 'user-agent') {
                if ($current === null || $hasRule) {
                    if ($current !== null) {
                        $groups[] = $current;
                    }
                    $current = ['agents'=>[], 'rules'=>[], 'delay'=>null, 'rate'=>null];
                    $hasRule = false;
                }
                if ($value !== '') {
                    $current['agents'][] = strtolower($value);
                }
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (($name === 'allow' || $name === 'disallow') && $value !== '') {
                $current['rules'][] = ['type'=>$name === 'allow' ? 'allow' : 'disallow', 'pattern'=>$value];
                $hasRule = true;
            } elseif ($name === 'crawl-delay' && preg_match('/^(?:[0-9]+)(?:\.[0-9]{1,3})?$/D', $value)) {
                $delay = (float) $value;
                if ($delay >= 0 && $delay <= 300) {
                    $current['delay'] = $delay;
                    $hasRule = true;
                }
            } elseif ($name === 'request-rate' && preg_match('~^([1-9][0-9]{0,3})\s*/\s*([1-9][0-9]{0,5})$~D', $value, $match)) {
                $current['rate'] = ['requests'=>(int)$match[1], 'seconds'=>(int)$match[2]];
                $hasRule = true;
            }
        }
        if ($current !== null) {
            $groups[] = $current;
        }
        return $groups;
    }

    private function selectGroups(string $userAgent): void
    {
        $specificity = -1;
        $selected = [];
        foreach ($this->groups as $group) {
            $groupSpecificity = -1;
            foreach ($group['agents'] as $candidate) {
                if ($candidate === '*') {
                    $groupSpecificity = max($groupSpecificity, 0);
                } elseif (str_contains($userAgent, $candidate)) {
                    $groupSpecificity = max($groupSpecificity, strlen($candidate));
                }
            }
            if ($groupSpecificity < 0) {
                continue;
            }
            if ($groupSpecificity > $specificity) {
                $specificity = $groupSpecificity;
                $selected = [$group];
            } elseif ($groupSpecificity === $specificity) {
                $selected[] = $group;
            }
        }
        foreach ($selected as $group) {
            array_push($this->rules, ...$group['rules']);
            if ($group['delay'] !== null) {
                $this->crawlDelay = max($this->crawlDelay ?? 0.0, $group['delay']);
            }
            if ($group['rate'] !== null &&
                ($this->requestRate === null ||
                 $group['rate']['requests'] / $group['rate']['seconds'] <
                 $this->requestRate['requests'] / $this->requestRate['seconds'])) {
                $this->requestRate = $group['rate'];
            }
        }
    }

    private function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        if ($anchored) {
            $pattern = substr($pattern, 0, -1);
        }
        $quoted = preg_quote($pattern, '~');
        $regex = '~^' . str_replace('\\*', '.*', $quoted) . ($anchored ? '$' : '') . '~';
        return preg_match($regex, $path) === 1;
    }
}
