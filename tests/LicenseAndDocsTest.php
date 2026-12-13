<?php

use EgyptDevRu\FilamentProjectPassport\Pages\DocumentationPage;
use EgyptDevRu\FilamentProjectPassport\Pages\StatusPage;
use EgyptDevRu\FilamentProjectPassport\Services\DocumentationScanner;
use EgyptDevRu\FilamentProjectPassport\Services\LicenseApiClient;
use EgyptDevRu\FilamentProjectPassport\Support\DocumentationVisibility;
use EgyptDevRu\FilamentProjectPassport\Support\InstallationStatus;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseApiGateway;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseErrorCode;
use EgyptDevRu\FilamentProjectPassport\Support\LicenseProduct;
use EgyptDevRu\FilamentProjectPassport\Support\PageAuthorizer;
use EgyptDevRu\FilamentProjectPassport\Support\SupportCoverage;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // Scanner/page unit tests run under APP_ENV=testing; allow docs content unless a test opts out.
    config()->set('filament-project-passport.docs.allow_non_production', true);
});

function makeAuthUser(string $email = 'user@example.com', bool $isAdmin = false): Authenticatable
{
    return new class($email, $isAdmin) implements Authenticatable
    {
        public function __construct(
            public string $email,
            public bool $is_admin,
        ) {}

        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): mixed
        {
            return 1;
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): ?string
        {
            return null;
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return 'remember_token';
        }
    };
}

/**
 * Open panel access for non-admin users in docs/license navigation tests.
 * Both flags must be false — PageAuthorizer ORs them, and a partial
 * config()->set() array would otherwise leave restrict_non_production as true via ??.
 *
 * @return array{restricted_to_admins: false, restrict_non_production: false, allowed_emails: list<string>, gate_name: null, permission: null}
 */
function openAuthorizationConfig(): array
{
    return [
        'restricted_to_admins' => false,
        'restrict_non_production' => false,
        'allowed_emails' => [],
        'gate_name' => null,
        'permission' => null,
    ];
}

it('resolves the license endpoint outside of config', function () {
    $client = new LicenseApiClient;
    $reflection = new ReflectionClass($client);

    expect($reflection->hasConstant('API_BASE_DOMAIN'))->toBeFalse()
        ->and($reflection->hasConstant('API_ENDPOINT_PATH'))->toBeFalse()
        ->and($client->endpoint())->toBe('https://en.egyptdev.ru/api/v1/license-check')
        ->and(LicenseApiGateway::origin())->toBe('https://en.egyptdev.ru')
        ->and(config('filament-project-passport'))->not->toHaveKey('api_url')
        ->and(config('filament-project-passport'))->not->toHaveKey('api_domain')
        ->and(config('filament-project-passport'))->not->toHaveKey('license_endpoint');
});

it('sets http protocol version via guzzle options without raw curl http version', function () {
    $client = new LicenseApiClient;
    $method = (new ReflectionClass($client))->getMethod('httpClientOptions');
    $method->setAccessible(true);

    $options = $method->invoke($client);

    expect($options)->toBe(['version' => '2.0'])
        ->and($options)->not->toHaveKey('curl');
});

it('caches license responses per host for twelve hours', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'developer_name' => 'Example Agency',
            'email' => 'agency@example.com',
            'phone' => '+10000000000',
            'support_warranty_until' => '2027-01-01',
            'client_name' => 'Example Client',
            'project_name' => 'Example Project',
        ], 200),
    ]);

    config()->set('app.url', 'https://app.test');

    $client = app(LicenseApiClient::class);
    $first = $client->fetch();
    $second = $client->fetch();

    expect($first['is_official'])->toBeTrue()
        ->and($first['from_cache'])->toBeFalse()
        ->and($second['from_cache'])->toBeTrue()
        ->and($second['project_name'])->toBe('Example Project');

    Http::assertSentCount(1);
});

it('normalizes license check hosts to lowercase without www', function () {
    $client = new LicenseApiClient;
    $resolve = (new ReflectionClass($client))->getMethod('resolveHost');
    $resolve->setAccessible(true);
    $cacheKey = (new ReflectionClass($client))->getMethod('cacheKey');
    $cacheKey->setAccessible(true);

    config()->set('app.url', 'https://WWW.Example.com/path');

    $host = $resolve->invoke($client);

    expect($host)->toBe('example.com')
        ->and($cacheKey->invoke($client))->toBe($cacheKey->invoke($client, 'example.com'))
        ->and($cacheKey->invoke($client, 'WWW.Example.com'))->toBe($cacheKey->invoke($client, 'example.com'));

    config()->set('app.url', 'https://Example.COM');
    expect($resolve->invoke($client))->toBe('example.com');
});

it('builds a stable product identifier from a display name', function () {
    $sample = 'Egypt Dev . example Test InsTallation';

    expect(LicenseProduct::fromAppName($sample))->not->toBe('')
        ->and(LicenseProduct::fromAppName($sample))->toBe(LicenseProduct::fromAppName($sample))
        ->and(LicenseProduct::fromAppName('RSL CRM'))->not->toBe(LicenseProduct::fromAppName($sample))
        ->and(LicenseProduct::fromAppName('   '))->toBe('');
});

it('prefers app.developer_product_name over APP_NAME when preparing the product token', function () {
    config()->set('app.name', 'Egypt Dev . example Test InsTallation');
    config()->set('app.developer_product_name', 'RSL CRM');
    config()->set('app.developer_product_key', null);

    $fromDeveloper = LicenseProduct::prepare();

    config()->set('app.developer_product_name', '');

    $fromAppName = LicenseProduct::prepare();

    expect($fromDeveloper)->not->toBe('')
        ->and($fromAppName)->not->toBe('')
        ->and($fromDeveloper)->not->toBe($fromAppName)
        ->and($fromDeveloper)->toBe(LicenseProduct::fromAppName('RSL CRM'))
        ->and($fromAppName)->toBe(LicenseProduct::fromAppName('Egypt Dev . example Test InsTallation'));
});

it('builds a license key proof only when developer_product_key is a UUID', function () {
    config()->set('app.developer_product_name', 'RSL CRM');
    config()->set('app.developer_product_key', 'ILLEGAL_COPY');

    expect(LicenseProduct::prepareLicenseKey())->toBe('');

    config()->set('app.developer_product_key', '');
    expect(LicenseProduct::prepareLicenseKey())->toBe('');

    config()->set('app.developer_product_key', null);
    expect(LicenseProduct::prepareLicenseKey())->toBe('');

    $uuid = '018f2d9f-7c3a-7b1e-9c4d-1a2b3c4d5e6f';
    config()->set('app.developer_product_key', $uuid);

    $expected = hash_hmac('sha256', 'RSLCRM', strtolower($uuid));

    expect(LicenseProduct::prepareLicenseKey())->toBe($expected);
});

it('keeps the host|product cache key when developer_product_key is empty', function () {
    $client = new LicenseApiClient;
    $cacheKey = (new ReflectionClass($client))->getMethod('cacheKey');
    $cacheKey->setAccessible(true);

    config()->set('app.developer_product_key', null);
    config()->set('app.developer_product_name', null);
    config()->set('app.name', 'Acme Panel');

    $product = LicenseProduct::prepare();
    $host = 'example.com';

    expect($cacheKey->invoke($client, $host))
        ->toBe('filament-project-passport.license.'.md5($host.'|'.$product))
        ->and($cacheKey->invoke($client, $host))
        ->not->toBe('filament-project-passport.license.'.md5($host.'|'.$product.'|'));
});

it('sends the normalized host and product token to the license api', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'domain_verified' => true,
            'developer_name' => 'Example Agency',
            'email' => 'agency@example.com',
            'phone' => null,
            'support_warranty_until' => null,
            'client_name' => null,
            'project_name' => null,
        ], 200),
    ]);

    config()->set('app.url', 'https://WWW.Example.ORG');
    config()->set('app.name', 'Egypt Dev . example Test InsTallation');
    config()->set('app.developer_product_name', null);
    config()->set('app.developer_product_key', null);

    $expectedProduct = LicenseProduct::prepare();

    app(LicenseApiClient::class)->forgetCache();
    app(LicenseApiClient::class)->fetch();

    Http::assertSent(function ($request) use ($expectedProduct): bool {
        $data = $request->data();

        return ($data['host'] ?? null) === 'example.org'
            && ($data['domain'] ?? null) === 'example.org'
            && ($data['product'] ?? null) === $expectedProduct
            && ! array_key_exists('license_key', $data)
            && $expectedProduct !== ''
            && $request->header('X-Application-Host')[0] === 'example.org'
            && $request->header('X-Application-Product')[0] === $expectedProduct;
    });
});

it('sends license_key when developer_product_key is configured', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'domain_verified' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    $uuid = '018f2d9f-7c3a-7b1e-9c4d-1a2b3c4d5e6f';
    config()->set('app.url', 'https://app.test');
    config()->set('app.developer_product_name', 'RSL CRM');
    config()->set('app.developer_product_key', $uuid);

    $expectedKey = LicenseProduct::prepareLicenseKey();

    app(LicenseApiClient::class)->forgetCache();
    app(LicenseApiClient::class)->fetch();

    Http::assertSent(function ($request) use ($expectedKey): bool {
        $data = $request->data();

        return ($data['license_key'] ?? null) === $expectedKey
            && $expectedKey !== ''
            && $request->header('X-Application-License-Key')[0] === $expectedKey;
    });
});

it('isolates license cache keys by host and product', function () {
    $client = new LicenseApiClient;
    $cacheKey = (new ReflectionClass($client))->getMethod('cacheKey');
    $cacheKey->setAccessible(true);

    config()->set('app.developer_product_name', null);
    config()->set('app.developer_product_key', null);
    config()->set('app.name', 'Acme Panel');
    $keyA = $cacheKey->invoke($client, 'example.com');

    config()->set('app.name', 'Other Panel');
    $keyB = $cacheKey->invoke($client, 'example.com');

    expect($keyA)->not->toBe($keyB)
        ->and($cacheKey->invoke($client, 'example.com', LicenseProduct::fromAppName('Acme Panel')))
        ->toBe($keyA);
});

it('fails gracefully when the license api is unreachable', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response('Server Error', 500),
    ]);

    config()->set('app.url', 'https://app.test');

    $result = app(LicenseApiClient::class)->fetch();

    expect($result['is_official'])->toBeFalse()
        ->and($result['request_failed'])->toBeTrue()
        ->and($result['error_code'])->toBe(LicenseErrorCode::HTTP_500)
        ->and($result['project_name'])->toBeNull()
        ->and(app(LicenseApiClient::class)->allowsDocumentation())->toBeFalse();
});

it('marks cloudflare failures as undefined status with error codes', function () {
    config()->set('app.url', 'https://app.test');

    Http::fake([
        'en.egyptdev.ru/*' => Http::response('<html>cloudflare cf-ray</html>', 403),
    ]);

    $cloudflare = app(LicenseApiClient::class)->fetch();

    expect($cloudflare['request_failed'])->toBeTrue()
        ->and($cloudflare['error_code'])->toBe(LicenseErrorCode::CF_BLOCK)
        ->and(LicenseErrorCode::isUndefinedStatus($cloudflare))->toBeTrue()
        ->and(app(LicenseApiClient::class)->allowsDocumentation())->toBeFalse();
});

it('marks invalid json responses as undefined status', function () {
    config()->set('app.url', 'https://app.test');

    Http::fake([
        'en.egyptdev.ru/*' => Http::response('not-json', 200),
    ]);

    $invalidJson = app(LicenseApiClient::class)->fetch();

    expect($invalidJson['error_code'])->toBe(LicenseErrorCode::JSON_INVALID)
        ->and($invalidJson['request_failed'])->toBeTrue()
        ->and(app(LicenseApiClient::class)->allowsDocumentation())->toBeFalse();
});

it('caches failed license checks so the api is not hammered', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response('Server Error', 500),
    ]);

    config()->set('app.url', 'https://app.test');

    $client = app(LicenseApiClient::class);
    $first = $client->fetch();
    $second = $client->fetch();

    expect($first['request_failed'])->toBeTrue()
        ->and($second['from_cache'])->toBeTrue()
        ->and($second['request_failed'])->toBeTrue();

    Http::assertSentCount(1);
});

it('treats string and integer official flags as boolean true', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => 'true',
            'project_name' => 'Example Project',
        ], 200),
    ]);

    config()->set('app.url', 'https://app.test');

    expect(app(LicenseApiClient::class)->fetch()['is_official'])->toBeTrue();
});

it('invalidates license when APP_NAME is still the Laravel default', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    config()->set('app.url', 'https://app.test');
    config()->set('app.name', 'Laravel');

    $client = app(LicenseApiClient::class);
    $client->forgetCache();
    $result = $client->fetch();

    expect($client->usesDefaultAppName())->toBeTrue()
        ->and($result['is_official'])->toBeFalse()
        ->and($result['request_failed'])->toBeTrue()
        ->and($result['error_code'])->toBe(LicenseErrorCode::APP_NAME_DEFAULT)
        ->and($client->isOfficial())->toBeFalse()
        ->and($client->allowsDocumentation())->toBeFalse();

    Http::assertNothingSent();
});

it('accepts a unique APP_NAME for an otherwise official license', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    config()->set('app.url', 'https://app.test');
    config()->set('app.name', 'Acme Panel');

    $client = app(LicenseApiClient::class);
    $client->forgetCache();

    expect($client->usesDefaultAppName())->toBeFalse()
        ->and($client->isOfficial())->toBeTrue();
});

it('can bust the license cache', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::sequence()
            ->push(['is_official' => true, 'project_name' => 'Project One'], 200)
            ->push(['is_official' => true, 'project_name' => 'Project Two'], 200),
    ]);

    config()->set('app.url', 'https://app.test');

    $client = app(LicenseApiClient::class);
    expect($client->fetch()['project_name'])->toBe('Project One');

    $refreshed = $client->refresh();

    expect($refreshed['project_name'])->toBe('Project Two')
        ->and($refreshed['from_cache'])->toBeFalse();

    Http::assertSentCount(2);
});

it('rewrites internal markdown links for in-viewer navigation', function () {
    $docs = base_path('.docs');
    File::deleteDirectory($docs);
    File::ensureDirectoryExists($docs.'/guides');
    File::put($docs.'/index.md', "[Deploy](guides/deploy.md)\n\n[Missing](./nope.md)\n\n[External](https://example.com)");
    File::put($docs.'/guides/deploy.md', "# Deploy\n\n[Back](../index.md)");

    $scanner = app(DocumentationScanner::class);
    $indexKey = md5('index.md');
    $deployKey = md5('guides/deploy.md');

    $html = $scanner->renderByKey($indexKey);

    expect($html)->toContain('data-doc-key="'.$deployKey.'"')
        ->and($html)->toContain('fi-pp-doc-link')
        ->and($html)->toContain('fi-pp-doc-link-disabled')
        ->and($html)->toContain('target="_blank"')
        ->and($html)->not->toContain('href="guides/deploy.md"');

    File::deleteDirectory($docs);
});

it('does not read markdown outside the configured docs directory via path prefix', function () {
    $docs = base_path('.docs');
    $evil = base_path('.docs-evil');
    File::deleteDirectory($docs);
    File::deleteDirectory($evil);
    File::ensureDirectoryExists($docs);
    File::ensureDirectoryExists($evil);
    File::put($docs.'/safe.md', '# Safe');
    File::put($evil.'/secret.md', '# Secret');

    $scanner = app(DocumentationScanner::class);

    expect($scanner->renderFile($evil.'/secret.md'))->toBe('')
        ->and($scanner->renderByKey(md5('secret.md')))->toBeNull();

    File::deleteDirectory($docs);
    File::deleteDirectory($evil);
});

it('keeps the docs directory under the application root', function () {
    config()->set('filament-project-passport.docs.directory', '../../etc');

    $scanner = app(DocumentationScanner::class);
    $docsPath = realpath($scanner->docsPath()) ?: $scanner->docsPath();
    $base = realpath(base_path()) ?: base_path();

    expect(str_starts_with(
        str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $docsPath),
        rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $base), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
    ) || $docsPath === $base)->toBeTrue();
});

it('transforms mermaid fenced blocks into renderable diagram containers', function () {
    $docs = base_path('.docs');
    File::deleteDirectory($docs);
    File::ensureDirectoryExists($docs);
    File::put($docs.'/diagrams.md', <<<'MD'
# Diagrams

```mermaid
sequenceDiagram
    Alice->>Bob: Hello
```

```
flowchart TD
    A --> B
```

```php
echo 'not mermaid';
```
MD);

    $scanner = app(DocumentationScanner::class);
    $html = $scanner->renderByKey(md5('diagrams.md'));

    expect($html)->toContain('class="fi-pp-mermaid mermaid"')
        ->and($html)->toContain('sequenceDiagram')
        ->and($html)->toContain('flowchart TD')
        ->and($html)->toContain("echo 'not mermaid';")
        ->and($html)->toContain('language-php')
        ->and(substr_count($html, 'fi-pp-mermaid'))->toBe(2)
        ->and($html)->not->toContain('language-mermaid');

    File::deleteDirectory($docs);
});

it('builds a nested navigation tree for subfolders', function () {
    $docs = base_path('.docs');
    File::deleteDirectory($docs);
    File::ensureDirectoryExists($docs.'/API/nested');
    File::put($docs.'/00_index.md', '# Index');
    File::put($docs.'/API/01_overview.md', '# Overview');
    File::put($docs.'/API/nested/deep.md', '# Deep');

    $scanner = app(DocumentationScanner::class);
    $tree = $scanner->navigationTree();

    expect($tree)->toHaveCount(2)
        ->and($tree[0]['type'])->toBe('file')
        ->and($tree[0]['relative'])->toBe('00_index.md')
        ->and($tree[1]['type'])->toBe('folder')
        ->and($tree[1]['title'])->toBe('API')
        ->and($tree[1]['children'])->toHaveCount(2)
        ->and($tree[1]['children'][0]['type'])->toBe('file')
        ->and($tree[1]['children'][0]['relative'])->toBe('API/01_overview.md')
        ->and($tree[1]['children'][1]['type'])->toBe('folder')
        ->and($tree[1]['children'][1]['children'][0]['relative'])->toBe('API/nested/deep.md');

    File::deleteDirectory($docs);
});

it('hides documentation when the license is unofficial', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => false,
        ], 200),
    ]);

    expect(app(LicenseApiClient::class)->isOfficial())->toBeFalse()
        ->and(app(LicenseApiClient::class)->isKnownUnofficialFromCache())->toBeTrue()
        ->and(DocumentationPage::canAccess())->toBeFalse()
        ->and(DocumentationPage::getNavigationItems())->toBe([]);
});

it('does not call the license API while resolving documentation navigation', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    app(LicenseApiClient::class)->forgetCache();

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
        ], 200),
    ]);

    // Cold cache: nav stays visible (not known unofficial) and must not hit the network.
    expect(app(LicenseApiClient::class)->isKnownUnofficialFromCache())->toBeFalse()
        ->and(DocumentationPage::canAccess())->toBeTrue()
        ->and(app(LicenseApiClient::class)->allowsDocumentationFromCache())->toBeFalse();

    Http::assertNothingSent();
});

it('keeps documentation navigation visible while license status is undefined', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    Http::fake([
        'en.egyptdev.ru/*' => Http::response('upstream failure', 503),
    ]);

    $result = app(LicenseApiClient::class)->fetch();

    expect($result['request_failed'] ?? false)->toBeTrue()
        ->and(app(LicenseApiClient::class)->isKnownUnofficialFromCache())->toBeFalse()
        ->and(DocumentationPage::canAccess())->toBeTrue()
        ->and(app(LicenseApiClient::class)->allowsDocumentationFromCache())->toBeFalse();
});

it('shows documentation navigation from cache without a second API call', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    expect(app(LicenseApiClient::class)->isOfficial())->toBeTrue();

    Http::fake([
        'en.egyptdev.ru/*' => Http::response(['is_official' => false], 200),
    ]);

    expect(DocumentationPage::canAccess())->toBeTrue();
    Http::assertNothingSent();
});

it('shows documentation when the license is official', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    expect(app(LicenseApiClient::class)->isOfficial())->toBeTrue()
        ->and(DocumentationPage::canAccess())->toBeTrue();
});

it('keeps documentation available when installation is verified but warranties expired', function () {
    config()->set('filament-project-passport.authorization', openAuthorizationConfig());
    config()->set('app.url', 'https://app.test');

    $user = makeAuthUser('user@example.com');
    auth()->login($user);

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'domain_verified' => true,
            'support_warranty_until' => '2020-01-01',
            'extended_support_warranty_until' => '2020-06-01',
            'project_name' => 'Example Project',
        ], 200),
    ]);

    $license = app(LicenseApiClient::class)->fetch();

    expect($license['is_official'])->toBeTrue()
        ->and($license['domain_verified'])->toBeTrue()
        ->and($license['extended_support_warranty_until'])->toBe('2020-06-01')
        ->and(InstallationStatus::isVerified($license))->toBeTrue()
        ->and(SupportCoverage::isSupportActive($license))->toBeFalse()
        ->and(SupportCoverage::isVerifiedWithoutActiveSupport($license))->toBeTrue()
        ->and(DocumentationPage::canAccess())->toBeTrue();
});

it('hides documentation content outside production unless overridden', function () {
    config()->set('filament-project-passport.docs.allow_non_production', false);

    $docs = base_path('.docs');
    File::deleteDirectory($docs);
    File::ensureDirectoryExists($docs);
    File::put($docs.'/secret.md', '# Secret docs');

    expect(app()->environment())->not->toBe('production')
        ->and(DocumentationVisibility::contentAllowed())->toBeFalse()
        ->and(app(DocumentationScanner::class)->listMarkdownFiles())->toBeEmpty()
        ->and(app(DocumentationScanner::class)->renderFile($docs.'/secret.md'))->toBe('');

    $page = app(DocumentationPage::class);
    expect($page->documentationContentAllowed())->toBeFalse();

    $page->loadPageData();

    expect($page->documents)->toBe([])
        ->and($page->getActiveDocumentHtmlProperty())->toBe('');

    File::deleteDirectory($docs);
});

it('allows documentation content outside production when configured', function () {
    config()->set('filament-project-passport.docs.allow_non_production', true);

    $docs = base_path('.docs');
    File::deleteDirectory($docs);
    File::ensureDirectoryExists($docs);
    File::put($docs.'/guide.md', '# Guide');

    expect(DocumentationVisibility::contentAllowed())->toBeTrue()
        ->and(app(DocumentationScanner::class)->listMarkdownFiles())->toHaveCount(1);

    File::deleteDirectory($docs);
});

it('allows documentation content in production without the non-production override', function () {
    config()->set('filament-project-passport.docs.allow_non_production', false);
    app()->detectEnvironment(fn (): string => 'production');

    expect(app()->isProduction())->toBeTrue()
        ->and(DocumentationVisibility::contentAllowed())->toBeTrue();
});

it('treats extended warranty as active egyptdev support', function () {
    $license = [
        'is_official' => true,
        'domain_verified' => true,
        'support_warranty_until' => '2020-01-01',
        'extended_support_warranty_until' => now()->addMonth()->toDateString(),
    ];

    expect(SupportCoverage::isSupportActive($license))->toBeTrue()
        ->and(SupportCoverage::isDomainVerified($license))->toBeTrue()
        ->and(InstallationStatus::isVerified($license))->toBeTrue();
});

it('marks official licenses as installation verified even when warranties expired', function () {
    $license = [
        'is_official' => true,
        'domain_verified' => false,
        'support_warranty_until' => '2020-01-01',
        'extended_support_warranty_until' => '2020-06-01',
        'request_failed' => false,
    ];

    expect(InstallationStatus::resolve($license))->toBe(InstallationStatus::VERIFIED)
        ->and(InstallationStatus::isVerified($license))->toBeTrue()
        ->and(InstallationStatus::label($license))->toBe('Installation verified')
        ->and(SupportCoverage::isDomainVerified($license))->toBeFalse()
        ->and(SupportCoverage::isSupportActive($license))->toBeFalse()
        ->and(SupportCoverage::isVerifiedWithoutActiveSupport($license))->toBeTrue();
});

it('reads domain verification from domain_verified independently of is_official', function () {
    expect(SupportCoverage::isDomainVerified([
        'is_official' => true,
        'domain_verified' => true,
    ]))->toBeTrue()
        ->and(SupportCoverage::isDomainVerified([
            'is_official' => true,
            'domain_verified' => false,
        ]))->toBeFalse()
        ->and(SupportCoverage::isDomainVerified([
            'is_official' => false,
            'domain_verified' => true,
        ]))->toBeTrue()
        ->and(InstallationStatus::resolve([
            'is_official' => false,
            'domain_verified' => true,
            'request_failed' => false,
        ]))->toBe(InstallationStatus::UNVERIFIED);
});

it('marks unsuccessful official checks as unverified installation', function () {
    $license = [
        'is_official' => false,
        'request_failed' => false,
    ];

    expect(InstallationStatus::resolve($license))->toBe(InstallationStatus::UNVERIFIED)
        ->and(InstallationStatus::isUnverified($license))->toBeTrue()
        ->and(InstallationStatus::label($license))->toBe('Unverified installation');
});

it('marks failed license checks as unknown installation status', function () {
    $license = [
        'is_official' => false,
        'request_failed' => true,
        'error_code' => LicenseErrorCode::HTTP_500,
    ];

    expect(InstallationStatus::resolve($license))->toBe(InstallationStatus::UNKNOWN)
        ->and(InstallationStatus::isUnknown($license))->toBeTrue()
        ->and(InstallationStatus::label($license))->toBe('Unknown');
});

it('resolves installation status from the cached license payload without a second API call', function () {
    config()->set('app.url', 'https://app.test');

    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    $client = app(LicenseApiClient::class);

    expect($client->isOfficial())->toBeTrue();

    Http::fake([
        'en.egyptdev.ru/*' => Http::response(['is_official' => false], 200),
    ]);

    $cached = $client->cachedPayload();

    expect($cached)->not->toBeNull()
        ->and(InstallationStatus::resolve($cached))->toBe(InstallationStatus::VERIFIED);

    Http::assertNothingSent();
});

it('denies page access when restricted and user is not an admin', function () {
    config()->set('filament-project-passport.authorization', [
        'restricted_to_admins' => true,
        'restrict_non_production' => true,
        'allowed_emails' => [],
        'gate_name' => null,
        'permission' => null,
    ]);

    $user = makeAuthUser('user@example.com', isAdmin: false);

    expect(PageAuthorizer::canAccess($user))->toBeFalse();
});

it('denies non-admin access when only restricted_to_admins is true', function () {
    config()->set('filament-project-passport.authorization', [
        'restricted_to_admins' => true,
        'restrict_non_production' => false,
        'allowed_emails' => [],
        'gate_name' => null,
        'permission' => null,
    ]);

    $user = makeAuthUser('user@example.com', isAdmin: false);

    expect(PageAuthorizer::canAccess($user))->toBeFalse();
});

it('denies non-admin access when only restrict_non_production is true', function () {
    config()->set('filament-project-passport.authorization', [
        'restricted_to_admins' => false,
        'restrict_non_production' => true,
        'allowed_emails' => [],
        'gate_name' => null,
        'permission' => null,
    ]);

    $admin = makeAuthUser('admin@example.com', isAdmin: true);
    $user = makeAuthUser('user@example.com', isAdmin: false);

    expect(PageAuthorizer::canAccess($admin))->toBeTrue()
        ->and(PageAuthorizer::canAccess($user))->toBeFalse();
});

it('allows non-admin access only when both admin restriction flags are false', function () {
    config()->set('filament-project-passport.authorization', [
        'restricted_to_admins' => false,
        'restrict_non_production' => false,
        'allowed_emails' => [],
        'gate_name' => null,
        'permission' => null,
    ]);

    $user = makeAuthUser('user@example.com', isAdmin: false);

    expect(PageAuthorizer::canAccess($user))->toBeTrue();
});

it('allows page access for allow-listed emails', function () {
    config()->set('filament-project-passport.authorization', [
        'restricted_to_admins' => true,
        'allowed_emails' => ['admin@example.com'],
        'gate_name' => null,
        'permission' => null,
    ]);

    $user = makeAuthUser('admin@example.com');

    expect(PageAuthorizer::canAccess($user))->toBeTrue();
});

it('exposes a developer log payload for the status easter egg', function () {
    Http::fake([
        'en.egyptdev.ru/*' => Http::response([
            'is_official' => true,
            'project_name' => 'Example Project',
        ], 200),
    ]);

    config()->set('app.url', 'https://app.test');

    $page = app(StatusPage::class);
    $page->license = app(LicenseApiClient::class)->fetch();

    $log = $page->getDeveloperLog();

    expect($log)->toHaveKeys(['opened_at', 'application_host', 'cache_key', 'endpoint', 'api_response'])
        ->and($log['api_response']['project_name'])->toBe('Example Project')
        ->and($log['endpoint'])->toBe('https://en.egyptdev.ru/api/v1/license-check');
});
