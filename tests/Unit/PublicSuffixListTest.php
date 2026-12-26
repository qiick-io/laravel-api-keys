<?php

declare(strict_types=1);

use Qiick\ApiKeys\PublicSuffixListService;
use Qiick\ApiKeys\RequestRestrictionsData;

mutates(PublicSuffixListService::class);

it('loads the suffix list only once for wildcard origin validation', function (): void {
    $resolutions = 0;
    app()->resolving(PublicSuffixListService::class, function () use (&$resolutions): void {
        $resolutions++;
    });

    new RequestRestrictionsData(origins: ['https://example.com']);
    expect($resolutions)->toBe(0);

    new RequestRestrictionsData(origins: ['https://*.example.com', 'https://*.example.co.uk']);
    new RequestRestrictionsData(origins: ['https://*.example.org']);
    expect($resolutions)->toBe(1);
});

it('follows the Public Suffix List rules, private section included', function (string $domain, bool $isPublicSuffix): void {
    expect(app(PublicSuffixListService::class)->isPublicSuffix($domain))->toBe($isPublicSuffix);
})->with([
    'top-level domain' => ['com', true],
    'unlisted top-level label (implicit *)' => ['notatld', true],
    'registrable domain' => ['example.com', false],
    'ICANN second level' => ['co.uk', true],
    'mixed case' => ['Co.UK', true],
    'below a second-level suffix' => ['example.co.uk', false],
    'private section' => ['github.io', true],
    'below a private suffix' => ['myapp.github.io', false],
    'added plain rule agric.bw' => ['agric.bw', true],
    'removed plain rule adimo.co.uk' => ['adimo.co.uk', false],
    'added wildcard rule *.host.cloud' => ['tenant.host.cloud', true],
    'wildcard rule *.ck' => ['foo.ck', true],
    'exception rule !www.ck' => ['www.ck', false],
    'below a wildcard match' => ['example.foo.ck', false],
    'IDN rule in punycode' => ['xn--fiqs8s', true],
]);

it('keeps multi-label IDN rules whose UTF-8 bytes include 0x85', function (): void {
    // 公司.cn: "公" is e5 85 ac, and 0x85 is a line break to a byte-wise \R.
    $suffixList = app(PublicSuffixListService::class);

    expect($suffixList->isPublicSuffix('xn--55qx5d.cn'))->toBeTrue()
        ->and($suffixList->isPublicSuffix('xn--55qx5d.hk'))->toBeTrue()
        ->and($suffixList->isPublicSuffix('example.xn--55qx5d.cn'))->toBeFalse();
});

it('holds only ASCII rules in the bundled snapshot', function (): void {
    $rules = require __DIR__.'/../../resources/public_suffix_list.php';
    $nonAsciiRules = array_filter(array_keys($rules), fn (string $rule): bool => preg_match('/[^\x20-\x7e]/', $rule) === 1);

    expect($nonAsciiRules)->toBe([]);
});
