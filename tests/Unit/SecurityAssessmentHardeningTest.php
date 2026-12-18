<?php

/*
 * Guards for the 2026-11 black-box security assessment (F-01 ~ F-10) and the
 * dependency CVEs fixed with it. These only read packaging files.
 */

use Symfony\Component\Yaml\Yaml;

function productionNginxSite(): string
{
    // Included in the server block of the serversideup/php base image site (server-opts.d/*.conf).
    return file_get_contents(dirname(__DIR__, 2).'/docker/production/etc/nginx/server-opts.d/coolify.conf');
}

it('hides the nginx and PHP versions', function (string $dockerfile, string $site) {
    $root = dirname(__DIR__, 2);

    // server_tokens is rendered by the base image nginx.conf template from NGINX_SERVER_TOKENS.
    expect(file_get_contents($root.'/'.$dockerfile))->toContain('ENV NGINX_SERVER_TOKENS=off')
        ->and(file_get_contents($root.'/'.$site))->toContain('fastcgi_hide_header X-Powered-By;');
})->with([
    'production' => ['docker/production/Dockerfile', 'docker/production/etc/nginx/server-opts.d/coolify.conf'],
    'development' => ['docker/development/Dockerfile', 'docker/development/etc/nginx/server-opts.d/coolify.conf'],
]);

it('limits the request body to post_max_size (CVE-2026-109618 hardening)', function (string $dockerfile) {
    expect(file_get_contents(dirname(__DIR__, 2).'/'.$dockerfile))
        ->toContain('ENV NGINX_CLIENT_MAX_BODY_SIZE=256M')
        ->not->toContain('NGINX_CLIENT_MAX_BODY_SIZE=2048M');
})->with(['docker/production/Dockerfile', 'docker/development/Dockerfile']);

it('does not serve the Vite build manifest (F-01 / F-07)', function () {
    expect(productionNginxSite())
        ->toMatch('/location = \/build\/manifest\.json \{[^}]*return 404;/s');
});

it('serves hashed build assets with an immutable cache policy', function () {
    expect(productionNginxSite())
        ->toMatch('/location \^~ \/build\/assets\/ \{[^}]*immutable[^}]*nosniff/s');
});

it('proxies only the Pusher client path and the terminal socket through the panel port (F-03 / F-06)', function (string $site) {
    $contents = file_get_contents(dirname(__DIR__, 2).'/'.$site);

    expect($contents)
        ->toMatch('/location \/app\/ \{[^}]*proxy_pass http:\/\/127\.0\.0\.1:6001;/s')
        ->toMatch('/location = \/terminal\/ws \{[^}]*proxy_pass http:\/\/127\.0\.0\.1:6002;/s')
        ->not->toContain('location /apps');
})->with([
    'production' => ['docker/production/etc/nginx/server-opts.d/coolify.conf'],
    'development' => ['docker/development/etc/nginx/server-opts.d/coolify.conf'],
]);

it('publishes the panel, Reverb and the terminal on loopback by default (F-03 / F-06)', function (string $composeFile) {
    $ports = Yaml::parseFile(dirname(__DIR__, 2).'/'.$composeFile)['services']['coolify']['ports'];

    expect($ports)
        ->toContain('${COOLIFY_BIND_ADDRESS:-127.0.0.1}:${APP_PORT:-8000}:8080')
        ->toContain('${COOLIFY_REALTIME_BIND_ADDRESS:-127.0.0.1}:${REVERB_PORT:-${SOKETI_PORT:-6001}}:6001')
        ->toContain('${COOLIFY_REALTIME_BIND_ADDRESS:-127.0.0.1}:6002:6002');
})->with([
    'production compose' => ['docker-compose.prod.yml'],
    'nightly production compose' => ['other/nightly/docker-compose.prod.yml'],
]);

it('connects the terminal through the page port instead of a hard-coded 6002', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/resources/js/terminal.js'))
        ->toContain("port: window.location.port ? `:\${window.location.port}` : ''")
        ->not->toContain('port: ":6002"');
});

it('keeps the checkout port policy through the first container start', function (string $install, string $upgrade) {
    $root = dirname(__DIR__, 2);
    expect(file_get_contents("$root/$install"))
        ->toContain('cp "$PANEL_COMPOSE" /data/coolify/source/docker-compose.prod.yml')
        ->toContain('cp "$SCRIPT_DIR/upgrade.sh" /data/coolify/source/upgrade.sh');
    expect(file_get_contents("$root/$upgrade"))
        ->not->toContain('$CDN/docker-compose.prod.yml', 'fetch_config_file docker-compose.prod.yml')
        ->not->toContain('set_env_var "COOLIFY_REALTIME_BIND_ADDRESS" "0.0.0.0"');
})->with([
    'stable' => ['scripts/install.sh', 'scripts/upgrade.sh'],
    'nightly' => ['other/nightly/install.sh', 'other/nightly/upgrade.sh'],
]);

it('validates the bind address variables during install', function (string $script) {
    expect(file_get_contents(dirname(__DIR__, 2).'/'.$script))
        ->toContain('for BIND_VAR in COOLIFY_BIND_ADDRESS COOLIFY_REALTIME_BIND_ADDRESS; do')
        ->toContain('Ignoring invalid $BIND_VAR');
})->with([
    'install script' => ['scripts/install.sh'],
    'nightly install script' => ['other/nightly/install.sh'],
]);

it('pins patched runtime versions in the image', function (string $path) {
    $dockerfile = file_get_contents(dirname(__DIR__, 2).'/'.$path);

    preg_match('/^ARG NGINX_VERSION=1\.31\.(\d+)-r\d+$/m', $dockerfile, $nginx);
    preg_match('/^ARG CLOUDFLARED_VERSION=(\d{4}\.\d+\.\d+)$/m', $dockerfile, $cloudflared);
    preg_match('/^ARG SERVERSIDEUP_PHP_VERSION=8\.4\.(\d+)-fpm-nginx-alpine-v5\.(\d+)\.\d+$/m', $dockerfile, $php);

    // nginx 1.31.7: CVE-2026-15176/93479/95101/97205/97629.
    // nginx 1.31.9: CVE-2026-113425/118899/120967/120993/121810/123007/123633/123634/123640/125283.
    // nginx 1.31.10: CVE-2026-132779 (TLS 1.3 ssl_early_data CPU exhaustion).
    // nginx 1.31.11: CVE-2026-137663 and 5 more (2026-12).
    // cloudflared 2026.10.3: eMudhra CA compromise. PHP 8.4.27: CVE-2026-109618/109619 (PHP2Shell).
    // PHP 8.4.29: CVE-2026-128988 and 14 more (2026-12).
    expect((int) $nginx[1])->toBeGreaterThanOrEqual(11)
        ->and(version_compare($cloudflared[1], '2026.10.3', '>='))->toBeTrue()
        ->and((int) $php[1])->toBeGreaterThanOrEqual(29)
        // An exact PHP patch version and the serversideup v5 line (s6-overlay user-bundles.d).
        ->and((int) $php[2])->toBeGreaterThanOrEqual(2)
        ->and($dockerfile)->not->toContain('FROM node:24-alpine');
})->with(['docker/production/Dockerfile', 'docker/development/Dockerfile']);

it('pins Traefik lines that have the 2026-12 security fixes', function () {
    $traefik = collect(json_decode(file_get_contents(dirname(__DIR__, 2).'/upstream.json'), true)['traefik'])
        ->map(fn (array $pin) => $pin['version']);

    // v3.7.20 / v3.8.0: GHSA-3rh5-223h-cpwr, GHSA-42x2-976f-ph52, GHSA-9657-c2gv-wjpj (and every v3.7.18 fix).
    // v2.11.64: GHSA-9657-c2gv-wjpj, GHSA-rr42-h8r2-f28g, GHSA-p956-6gvv-mxqp, GHSA-cp28-5662-543f, GHSA-xv5x-242w-7hf7.
    // v3.8.1 / v3.7.21 / v2.11.65: GHSA-m3gr-xf9r-m4pm, GHSA-wggr-xpvg-397w, GHSA-h422-c34x-hh7w,
    // and GHSA-mr26-95m4-7g93 (v3 only).
    expect(version_compare($traefik['v3.8'], '3.8.1', '>='))->toBeTrue()
        ->and(version_compare($traefik['v3.7'], '3.7.21', '>='))->toBeTrue()
        ->and(version_compare($traefik['v2.11'], '2.11.65', '>='))->toBeTrue();
});

it('verifies the cloudflared download checksum', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/docker/production/Dockerfile'))
        ->toMatch('/^ARG CLOUDFLARED_SHA256_AMD64=[0-9a-f]{64}$/m')
        ->toMatch('/^ARG CLOUDFLARED_SHA256_ARM64=[0-9a-f]{64}$/m')
        ->toContain('sha256sum -c -')
        ->toContain('curl -fsSL "https://github.com/cloudflare/cloudflared/releases/download/');
});
