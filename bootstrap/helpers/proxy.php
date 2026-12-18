<?php

use App\Actions\Proxy\SaveProxyConfiguration;
use App\Actions\Server\StartSentinel;
use App\Enums\ProxyTypes;
use App\Models\Application;
use App\Models\Server;
use App\Support\ValidationPatterns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

function traefikAccessLogCommands(bool $enabled): array
{
    if (! $enabled) {
        return [];
    }

    return [
        '--accesslog=true',
        '--accesslog.filepath=/traefik/access.log',
        '--accesslog.format=json',
        '--accesslog.fields.headers.names.Cf-Connecting-Ip=keep',
        '--accesslog.fields.headers.names.Cf-Ipcountry=keep',
        '--accesslog.fields.headers.names.Cf-Cache-Status=keep',
        '--accesslog.fields.headers.names.Cf-Verified-Bot=keep',
        '--accesslog.fields.headers.names.Cf-Ray=keep',
        // Kept so Sentinel can resolve the real client IP behind a non-Cloudflare
        // reverse proxy (leftmost X-Forwarded-For entry) and report User-Agents/referrers.
        '--accesslog.fields.headers.names.X-Forwarded-For=keep',
        '--accesslog.fields.headers.names.User-Agent=keep',
        '--accesslog.fields.headers.names.Referer=keep',
    ];
}

function applyTrafficAnalyticsToProxyConfiguration(Server $server, string $configuration): string
{
    $config = parseProxyComposeYaml($configuration);

    if (! is_array($config)) {
        throw new RuntimeException('Proxy configuration must be a YAML mapping.');
    }

    $config = applyTrafficAnalyticsToProxyConfigArray($server, $config);

    return Yaml::dump($config, 12, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
}

/**
 * Parses a proxy Compose file so that it can be written back with Yaml::DUMP_OBJECT_AS_MAP and
 * Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE without changes: Docker Compose merge tags such as `!reset`
 * and `!override` stay TaggedValue objects, and an empty map stays a stdClass so that `{}` and `[]`
 * keep their type (Compose rejects `!override {}` for a list such as `volumes`).
 */
function parseProxyComposeYaml(string $configuration): mixed
{
    return proxyComposeMapsToArrays(Yaml::parse($configuration, Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_OBJECT_FOR_MAP));
}

function proxyComposeMapsToArrays(mixed $value): mixed
{
    if ($value instanceof TaggedValue) {
        return new TaggedValue($value->getTag(), proxyComposeMapsToArrays($value->getValue()));
    }

    if ($value instanceof stdClass) {
        $value = get_object_vars($value);
        if ($value === []) {
            return new stdClass;
        }
    }

    return is_array($value) ? array_map(proxyComposeMapsToArrays(...), $value) : $value;
}

/**
 * The value of a proxy Compose file without Docker Compose merge tags, for reading only.
 */
function withoutProxyComposeTags(mixed $value): mixed
{
    if ($value instanceof TaggedValue) {
        return withoutProxyComposeTags($value->getValue());
    }

    return is_array($value) ? array_map(withoutProxyComposeTags(...), $value) : $value;
}

/**
 * Changes a Compose list that may have a merge tag. The tag is kept when the list is unchanged or
 * the tag is `!override`. Other tags such as `!reset` make Compose ignore the value, so a changed
 * list is written without its tag.
 */
function updateTaggedProxyComposeList(mixed $value, Closure $update, string $error): mixed
{
    $list = $value instanceof TaggedValue ? $value->getValue() : $value;
    if ($list instanceof stdClass && get_object_vars($list) === []) {
        $list = [];
    }

    if (! is_array($list)) {
        throw new RuntimeException($error);
    }

    $updated = $update($list);

    if (! $value instanceof TaggedValue) {
        return $updated;
    }

    if ($updated === $list) {
        return $value;
    }

    return $value->getTag() === 'override' ? new TaggedValue('override', $updated) : $updated;
}

/**
 * Server proxy attribute that remembers the user's own `--accesslog*` Traefik flags while
 * traffic analytics replaces them with the managed set, so disabling can restore them exactly.
 */
const TRAEFIK_USER_ACCESSLOG_COMMANDS_KEY = 'traffic_analytics_user_accesslog_commands';

function isTraefikAccessLogCommand(mixed $command): bool
{
    if (! is_string($command)) {
        return false;
    }

    $flag = strtolower(explode('=', $command, 2)[0]);

    return $flag === '--accesslog' || str_starts_with($flag, '--accesslog.');
}

/**
 * Rotates the Traefik access log with BusyBox tools from the Alpine base image only (no package
 * install, no network). Uses copytruncate semantics: Traefik keeps its file handle and Sentinel's
 * tailer handles the truncation. Keeps at most 5 gzip-compressed rotations (access.log.1.gz..5.gz).
 * The environment overrides exist for tests; the sidecar does not set them.
 */
function traefikAccessLogRotationScript(): string
{
    return <<<'SH'
log="${TRAEFIK_ACCESS_LOG:-/traefik/access.log}"
max_bytes="${TRAEFIK_ACCESS_LOG_MAX_BYTES:-20971520}"
interval="${TRAEFIK_ACCESS_LOG_ROTATE_INTERVAL:-60}"
keep=5
while true; do
  size=$(stat -c %s "$log" 2>/dev/null || echo 0)
  if [ "$size" -gt "$max_bytes" ]; then
    rm -f "$log.$keep.gz"
    i=$((keep - 1))
    while [ "$i" -ge 1 ]; do
      if [ -f "$log.$i.gz" ]; then mv -f "$log.$i.gz" "$log.$((i + 1)).gz"; fi
      i=$((i - 1))
    done
    if cp "$log" "$log.1"; then
      : > "$log"
      gzip -f "$log.1"
    fi
  fi
  sleep "$interval"
done
SH;
}

/**
 * Replace the user's own access log flags with the managed set while analytics is enabled, and
 * restore them exactly when it is disabled. Flags that were never added by Coolify are kept.
 *
 * @param  array<int, mixed>  $commands
 * @return array<int, mixed>
 */
function applyTraefikAccessLogCommands(Server $server, array $commands, bool $enabled): array
{
    $managedCommands = traefikAccessLogCommands(true);
    $storedUserCommands = $server->proxy->get(TRAEFIK_USER_ACCESSLOG_COMMANDS_KEY);
    $hasStoredUserCommands = is_array($storedUserCommands);
    $userCommands = $hasStoredUserCommands ? array_values($storedUserCommands) : [];

    // Managed flags are Coolify's when their user flags were remembered on enable, or (analytics
    // enabled before flags were remembered) when the complete managed set is present. Otherwise a
    // matching flag such as `--accesslog=true` belongs to the user and is kept.
    $managedCommandsAddedByCoolify = $hasStoredUserCommands || array_diff($managedCommands, $commands) === [];
    if ($managedCommandsAddedByCoolify) {
        $commands = array_values(array_filter(
            $commands,
            fn (mixed $command): bool => ! in_array($command, $managedCommands, true)
        ));
    }

    if ($enabled) {
        foreach ($commands as $command) {
            if (isTraefikAccessLogCommand($command) && ! in_array($command, $userCommands, true)) {
                $userCommands[] = $command;
            }
        }

        $commands = [
            ...array_filter($commands, fn (mixed $command): bool => ! isTraefikAccessLogCommand($command)),
            ...$managedCommands,
        ];

        if ($storedUserCommands !== $userCommands) {
            $server->proxy->set(TRAEFIK_USER_ACCESSLOG_COMMANDS_KEY, $userCommands);
            $server->save();
        }
    } elseif ($hasStoredUserCommands) {
        foreach ($userCommands as $command) {
            if (! in_array($command, $commands, true)) {
                $commands[] = $command;
            }
        }

        $server->proxy->forget(TRAEFIK_USER_ACCESSLOG_COMMANDS_KEY);
        $server->save();
    }

    return array_values($commands);
}

/**
 * Container of the Traefik access log rotation sidecar that traffic analytics adds to the proxy.
 */
const TRAEFIK_LOGROTATE_CONTAINER = 'coolify-proxy-logrotate';

function applyTrafficAnalyticsToProxyConfigArray(Server $server, array $config): array
{
    $enabled = $server->isTrafficAnalyticsEnabled();

    if ($server->proxyType() === ProxyTypes::TRAEFIK->value) {
        data_set($config, 'services.traefik.command', updateTaggedProxyComposeList(
            data_get($config, 'services.traefik.command', []),
            fn (array $commands): array => applyTraefikAccessLogCommands($server, $commands, $enabled),
            'Traefik commands must be a YAML list.',
        ));
        unset($config['services']['traefik-logrotate']);

        if ($enabled && ! $server->isSwarm()) {
            $proxyPath = devHostDockerPath($server, $server->proxyPath());
            $config['services']['traefik-logrotate'] = [
                'container_name' => TRAEFIK_LOGROTATE_CONTAINER,
                'image' => 'alpine:3.24',
                'restart' => RESTART_MODE,
                'network_mode' => 'none',
                'volumes' => [
                    "{$proxyPath}:/traefik",
                ],
                'labels' => [
                    'coolify.managed=true',
                ],
                // Docker Compose interpolates `$VAR`, so every `$` is escaped as `$$`.
                'entrypoint' => ['/bin/sh', '-c', str_replace('$', '$$', traefikAccessLogRotationScript())],
            ];
        }
    } elseif ($server->proxyType() === ProxyTypes::CADDY->value) {
        // Caddy writes /traffic/access.log and Sentinel reads <trafficLogDirectory>/access.log, so both use one path.
        $trafficVolume = StartSentinel::trafficLogDirectory($server).':/traffic';
        data_set($config, 'services.caddy.volumes', updateTaggedProxyComposeList(
            data_get($config, 'services.caddy.volumes', []),
            function (array $volumes) use ($enabled, $trafficVolume): array {
                // Coolify owns /traffic: replace an older mount with a different source path.
                $volumes = array_values(array_filter($volumes, fn (mixed $volume): bool => ! isCaddyTrafficVolume($volume)));
                if ($enabled) {
                    $volumes[] = $trafficVolume;
                }

                return $volumes;
            },
            'Caddy volumes must be a YAML list.',
        ));
    }

    return $config;
}

/**
 * Server proxy attribute that remembers which Traefik environment variables Coolify added for the
 * DNS-01 provider, so a provider change or disabling removes exactly those.
 */
const TRAEFIK_DNS_CHALLENGE_ENV_KEYS = 'dns_challenge_env_keys';

const TRAEFIK_DNS_CHALLENGE_DEFAULT_RESOLVERS = '1.1.1.1:53,8.8.8.8:53';

/**
 * Traefik flags for the `dns` ACME resolver that issues the wildcard certificate through DNS-01.
 * The existing `letsencrypt` HTTP-01 resolver is not touched.
 *
 * @return array<int, string>
 */
function traefikDnsChallengeCommands(Server $server): array
{
    if ($server->wildcardCertificateDomain() === null) {
        return [];
    }

    $settings = $server->settings;
    $resolvers = filled($settings->dns_challenge_resolvers) ? $settings->dns_challenge_resolvers : TRAEFIK_DNS_CHALLENGE_DEFAULT_RESOLVERS;
    $commands = [
        '--certificatesresolvers.dns.acme.dnschallenge=true',
        "--certificatesresolvers.dns.acme.dnschallenge.provider={$settings->dns_challenge_provider}",
        "--certificatesresolvers.dns.acme.dnschallenge.resolvers={$resolvers}",
        '--certificatesresolvers.dns.acme.storage=/traefik/acme-dns.json',
    ];
    if (filled($settings->dns_challenge_email)) {
        $commands[] = "--certificatesresolvers.dns.acme.email={$settings->dns_challenge_email}";
    }

    return $commands;
}

function isTraefikDnsChallengeCommand(mixed $command): bool
{
    return is_string($command) && str_starts_with(strtolower($command), '--certificatesresolvers.dns.');
}

/**
 * Adds (or removes, when DNS-01 is off) the `dns` resolver flags and the provider credentials of
 * the Traefik service. Everything else in the configuration is kept.
 */
function applyDnsChallengeToProxyConfigArray(Server $server, array $config): array
{
    if ($server->proxyType() !== ProxyTypes::TRAEFIK->value || ! isset($config['services']['traefik'])) {
        return $config;
    }

    $commands = data_get($config, 'services.traefik.command', []);
    if (! is_array($commands)) {
        throw new RuntimeException('Traefik commands must be a YAML list.');
    }
    $commands = array_values(array_filter($commands, fn (mixed $command): bool => ! isTraefikDnsChallengeCommand($command)));
    data_set($config, 'services.traefik.command', [...$commands, ...traefikDnsChallengeCommands($server)]);

    $previousKeys = $server->proxy->get(TRAEFIK_DNS_CHALLENGE_ENV_KEYS, []);
    $previousKeys = is_array($previousKeys) ? $previousKeys : [];
    $credentials = $server->wildcardCertificateDomain() !== null ? (array) ($server->settings->dns_challenge_credentials ?? []) : [];

    $environment = data_get($config, 'services.traefik.environment', []);
    $environment = is_array($environment) ? $environment : [];
    $environment = array_is_list($environment) ? traefikEnvironmentListToMap($environment) : $environment;
    foreach ($previousKeys as $key) {
        unset($environment[$key]);
    }
    foreach ($credentials as $key => $value) {
        // Docker Compose interpolates `$VAR`, so every `$` in a secret is escaped as `$$`.
        $environment[$key] = str_replace('$', '$$', (string) $value);
    }

    if ($environment === []) {
        unset($config['services']['traefik']['environment']);
    } else {
        $config['services']['traefik']['environment'] = $environment;
    }

    $managedKeys = array_keys($credentials);
    if ($managedKeys !== $previousKeys) {
        if ($managedKeys === []) {
            $server->proxy->forget(TRAEFIK_DNS_CHALLENGE_ENV_KEYS);
        } else {
            $server->proxy->set(TRAEFIK_DNS_CHALLENGE_ENV_KEYS, $managedKeys);
        }
        $server->save();
    }

    return $config;
}

function applyDnsChallengeToProxyConfiguration(Server $server, string $configuration): string
{
    $config = Yaml::parse($configuration);

    if (! is_array($config)) {
        throw new RuntimeException('Proxy configuration must be a YAML mapping.');
    }

    return Yaml::dump(applyDnsChallengeToProxyConfigArray($server, $config), 12, 2);
}

/**
 * Traefik trusts X-Forwarded-* headers on the HTTP entrypoint from private ranges, so applications
 * behind a Cloudflare Tunnel see the original scheme (`https`) and client IP sent by cloudflared.
 */
const CLOUDFLARE_TUNNEL_TRAEFIK_TRUSTED_IPS_COMMAND = '--entrypoints.http.forwardedheaders.trustedips=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7';

/** The same for Caddy, as a caddy-docker-proxy global option on the proxy container. */
const CLOUDFLARE_TUNNEL_CADDY_TRUSTED_PROXIES_LABEL = 'caddy.servers.trusted_proxies=static private_ranges';

/**
 * Adds or removes the forwarded-header trust that Cloudflare Tunnel traffic needs, keeping
 * everything else in the proxy configuration.
 */
function applyCloudflareTunnelToProxyConfigArray(Server $server, array $config): array
{
    $enabled = (bool) $server->settings?->is_cloudflare_tunnel_ingress_enabled;

    if ($server->proxyType() === ProxyTypes::TRAEFIK->value) {
        $commands = data_get($config, 'services.traefik.command', []);
        if (! is_array($commands)) {
            throw new RuntimeException('Traefik commands must be a YAML list.');
        }
        $commands = array_values(array_filter($commands, fn (mixed $command) => $command !== CLOUDFLARE_TUNNEL_TRAEFIK_TRUSTED_IPS_COMMAND));
        if ($enabled) {
            $commands[] = CLOUDFLARE_TUNNEL_TRAEFIK_TRUSTED_IPS_COMMAND;
        }
        data_set($config, 'services.traefik.command', $commands);
    } elseif ($server->proxyType() === ProxyTypes::CADDY->value) {
        $labels = data_get($config, 'services.caddy.labels', []);
        [$key, $value] = explode('=', CLOUDFLARE_TUNNEL_CADDY_TRUSTED_PROXIES_LABEL, 2);
        if (is_array($labels) && array_is_list($labels)) {
            $labels = array_values(array_filter($labels, fn (mixed $label) => $label !== CLOUDFLARE_TUNNEL_CADDY_TRUSTED_PROXIES_LABEL));
            if ($enabled) {
                $labels[] = CLOUDFLARE_TUNNEL_CADDY_TRUSTED_PROXIES_LABEL;
            }
        } elseif (is_array($labels)) {
            unset($labels[$key]);
            if ($enabled) {
                $labels[$key] = $value;
            }
        }
        data_set($config, 'services.caddy.labels', $labels);
    }

    return $config;
}

function applyCloudflareTunnelToProxyConfiguration(Server $server, string $configuration): string
{
    $config = Yaml::parse($configuration);

    if (! is_array($config)) {
        throw new RuntimeException('Proxy configuration must be a YAML mapping.');
    }

    return Yaml::dump(applyCloudflareTunnelToProxyConfigArray($server, $config), 12, 2);
}

/**
 * Converts a Compose environment list (`KEY=value`) to a map so single keys can be replaced.
 *
 * @param  array<int, mixed>  $environment
 * @return array<string, mixed>
 */
function traefikEnvironmentListToMap(array $environment): array
{
    $map = [];
    foreach ($environment as $entry) {
        if (! is_string($entry) || $entry === '') {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $entry, 2), 2, null);
        $map[$key] = $value;
    }

    return $map;
}

/**
 * Whether a wildcard certificate for the base domain covers the host: the domain itself or a
 * host exactly one level below it (a wildcard does not cover `a.b.example.com`).
 */
function wildcardCertificateCovers(string $domain, string $host): bool
{
    $domain = strtolower(trim($domain, '.'));
    $host = strtolower(trim($host, '.'));

    if ($domain === '' || $host === '') {
        return false;
    }
    if ($host === $domain) {
        return true;
    }

    $suffix = '.'.$domain;
    if (! str_ends_with($host, $suffix)) {
        return false;
    }
    $label = substr($host, 0, -strlen($suffix));

    return $label !== '' && ! str_contains($label, '.');
}

/**
 * Switches Traefik HTTPS routers whose host the server's wildcard certificate covers from the
 * HTTP-01 `letsencrypt` resolver to the DNS-01 `dns` resolver, requesting the wildcard
 * certificate (`domain` + `*.domain`) for them. Labels of other routers, and all labels when the
 * server has no DNS-01 wildcard certificate, are returned unchanged.
 */
function applyWildcardCertificateLabels(Collection $labels, ?Server $server): Collection
{
    // A worker routed through the controller uses the certificate settings of the controller's proxy.
    $domain = $server?->trafficEntryServer()->wildcardCertificateDomain();
    if ($domain === null) {
        return $labels;
    }

    $routerHosts = [];
    foreach ($labels as $label) {
        if (is_string($label) && preg_match('/^traefik\.http\.routers\.([^.=]+)\.rule=Host\(`([^`]+)`\)/', $label, $matches)) {
            $routerHosts[$matches[1]] = $matches[2];
        }
    }

    $result = [];
    $additions = [];
    foreach ($labels as $key => $label) {
        if (is_string($label)
            && preg_match('/^traefik\.http\.routers\.([^.=]+)\.tls\.certresolver=letsencrypt$/', $label, $matches)
            && isset($routerHosts[$matches[1]])
            && wildcardCertificateCovers($domain, $routerHosts[$matches[1]])) {
            $router = $matches[1];
            $result[$key] = "traefik.http.routers.{$router}.tls.certresolver=dns";
            $additions[] = "traefik.http.routers.{$router}.tls.domains[0].main={$domain}";
            $additions[] = "traefik.http.routers.{$router}.tls.domains[0].sans=*.{$domain}";

            continue;
        }
        $result[$key] = $label;
    }
    foreach ($additions as $addition) {
        $result[] = $addition;
    }

    return collect($result);
}

/**
 * Final adjustments of generated proxy labels for the proxy that receives the server's traffic:
 * the DNS-01 wildcard certificate, then Cloudflare Tunnel.
 */
function applyProxyEntryLabels(Collection $labels, ?Server $server, bool $throughCloudflareTunnel = false): Collection
{
    return applyCloudflareTunnelLabels(applyWildcardCertificateLabels($labels, $server), $server, $throughCloudflareTunnel);
}

/**
 * Serves a resource's domains over plain HTTP when it chose to receive traffic through the Cloudflare Tunnel.
 * Cloudflare terminates TLS and cloudflared forwards to the proxy's HTTP port, so an HTTPS router
 * would never match and an HTTP-to-HTTPS redirect would loop.
 *
 * Traefik: each HTTPS router moves to the `http` entrypoint without TLS, keeping its middlewares
 * (access restrictions, basic auth, ...), and replaces its HTTP twin (the router with the same rule).
 * Caddy: site addresses become `http://host`, so Caddy requests no certificate and does not redirect.
 */
function applyCloudflareTunnelLabels(Collection $labels, ?Server $server, bool $throughCloudflareTunnel = false): Collection
{
    // Domains set to "direct" keep their HTTPS routers, so both entries work side by side.
    if (! $throughCloudflareTunnel || ! $server?->servesTrafficThroughCloudflareTunnel()) {
        return $labels;
    }

    $rules = [];
    $entryPoints = [];
    $routerServices = [];
    foreach ($labels as $label) {
        if (! is_string($label)) {
            continue;
        }
        if (preg_match('/^traefik\.http\.routers\.([^.=]+)\.rule=(.*)$/i', $label, $matches)) {
            $rules[$matches[1]] = $matches[2];
        } elseif (preg_match('/^traefik\.http\.routers\.([^.=]+)\.entrypoints=(.*)$/i', $label, $matches)) {
            $entryPoints[$matches[1]] = strtolower(trim($matches[2]));
        } elseif (preg_match('/^traefik\.http\.routers\.([^.=]+)\.service=(.*)$/i', $label, $matches)) {
            $routerServices[$matches[1]] = trim($matches[2]);
        }
    }

    $httpsRouters = array_keys(array_filter($entryPoints, fn (string $entryPoint) => $entryPoint === 'https'));
    $httpsRules = array_filter(array_map(fn (string $router) => $rules[$router] ?? null, $httpsRouters));
    $droppedRouters = [];
    foreach ($entryPoints as $router => $entryPoint) {
        if ($entryPoint === 'http' && isset($rules[$router]) && in_array($rules[$router], $httpsRules, true)) {
            $droppedRouters[$router] = true;
        }
    }
    $keptServices = [];
    foreach ($routerServices as $router => $service) {
        if (! isset($droppedRouters[$router])) {
            $keptServices[$service] = true;
        }
    }
    $droppedServices = [];
    foreach (array_keys($droppedRouters) as $router) {
        if (isset($routerServices[$router]) && ! isset($keptServices[$routerServices[$router]])) {
            $droppedServices[$routerServices[$router]] = true;
        }
    }

    $result = [];
    foreach ($labels as $key => $label) {
        if (! is_string($label)) {
            $result[$key] = $label;

            continue;
        }
        if (preg_match('/^traefik\.http\.routers\.([^.=]+)\./i', $label, $matches) && isset($droppedRouters[$matches[1]])) {
            continue;
        }
        if (preg_match('/^traefik\.http\.services\.([^.=]+)\./i', $label, $matches) && isset($droppedServices[$matches[1]])) {
            continue;
        }
        if (preg_match('/^traefik\.http\.routers\.([^.=]+)\.(entrypoints)=/i', $label, $matches) && in_array($matches[1], $httpsRouters, true)) {
            $result[$key] = "traefik.http.routers.{$matches[1]}.{$matches[2]}=http";

            continue;
        }
        if (preg_match('/^traefik\.http\.routers\.([^.=]+)\.tls(\.|=)/i', $label, $matches) && in_array($matches[1], $httpsRouters, true)) {
            continue;
        }
        if (preg_match('/^(caddy(?:_\d+)?)=(.*)$/', $label, $matches)) {
            $result[$key] = $matches[1].'='.cloudflareTunnelCaddySiteAddress($matches[2]);

            continue;
        }
        $result[$key] = $label;
    }

    // Compose requires a YAML list when labels are numeric and router removal leaves gaps.
    $hasOnlyIntegerKeys = count(array_filter(array_keys($result), 'is_int')) === count($result);

    return collect($hasOnlyIntegerKeys ? array_values($result) : $result);
}

/**
 * `https://a.example.com` and `http://a.example.com, https://a.example.com` become `http://a.example.com`.
 */
function cloudflareTunnelCaddySiteAddress(string $siteAddress): string
{
    $addresses = [];
    foreach (explode(',', $siteAddress) as $address) {
        $address = trim($address);
        if ($address === '') {
            continue;
        }
        $address = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $address);
        $address = (string) preg_replace('#:443$#', '', $address);
        $addresses['http://'.$address] = true;
    }

    return implode(', ', array_keys($addresses));
}

/**
 * True for a Caddy volume that mounts to the /traffic access-log directory (short or long syntax).
 */
function isCaddyTrafficVolume(mixed $volume): bool
{
    if (is_array($volume)) {
        return rtrim((string) data_get($volume, 'target'), '/') === '/traffic';
    }

    if (! is_string($volume)) {
        return false;
    }

    $parts = explode(':', $volume);

    return count($parts) >= 2 && rtrim($parts[1], '/') === '/traffic';
}

/**
 * Check if a network name is a Docker predefined system network.
 * These networks cannot be created, modified, or managed by docker network commands.
 *
 * @param  string  $network  Network name to check
 * @return bool True if it's a predefined network that should be skipped
 */
function isDockerPredefinedNetwork(string $network): bool
{
    // Only filter 'default' and 'host' to match existing codebase patterns
    // See: bootstrap/helpers/parsers.php:891, bootstrap/helpers/shared.php:689,748
    return in_array($network, ['default', 'host'], true);
}

function isUsableDockerNetworkName(mixed $network): bool
{
    return is_string($network)
        && $network !== ''
        && ! isDockerPredefinedNetwork($network)
        && ValidationPatterns::isValidDockerNetwork($network);
}

/**
 * Create a Docker network when it does not exist. The network name is always a single escaped argument.
 */
function dockerNetworkEnsureCommand(string $network, bool $overlay = false, bool $quietCreate = false): string
{
    $safe = escapeshellarg($network);
    $createFlags = $overlay
        ? '--driver overlay --attachable'
        : '--attachable';
    $quiet = $quietCreate ? ' >/dev/null' : '';

    return "docker network inspect {$safe} >/dev/null 2>&1 || docker network create {$createFlags} {$safe}{$quiet}";
}

/**
 * Create a bridge network that the proxy receives traffic from, with IPv6 when Docker can allocate it.
 * On an IPv4-only network, Docker forwards IPv6 clients through docker-proxy, so the proxy sees the
 * bridge gateway (172.x.0.1) instead of the client address (#3436). Falls back to IPv4 only when IPv6
 * is not available, or when Docker reports the IPv6 gateway with a prefix length (Docker 27.0 to 28.0.0,
 * moby/moby#49520), which the Docker CLI and Compose in the helper image cannot read. Like scripts/upgrade.sh.
 * An existing network is not changed.
 *
 * It is one `sh -c` script that always exits 0, so parseCommandsByLineForSudo() only puts sudo in front.
 * Do not add a suffix such as `|| true`: then the parser adds sudo inside the script.
 */
function dockerProxyNetworkEnsureCommand(string $network): string
{
    $script = 'net='.escapeshellarg($network)."\n".<<<'SH'
        docker network inspect "$net" >/dev/null 2>&1 && exit 0
        if docker network create --attachable --ipv6 "$net" >/dev/null 2>&1; then
            case "$(docker network inspect --format '{{range .IPAM.Config}}{{.Gateway}} {{end}}' "$net" 2>/dev/null)" in
                */*) docker network rm "$net" >/dev/null 2>&1 && docker network create --attachable "$net" >/dev/null ;;
            esac
        else
            docker network create --attachable "$net" >/dev/null
        fi
        exit 0
        SH;

    return 'sh -c '.escapeShellValue($script);
}

/**
 * Connects coolify-proxy to $network without making it the default gateway of the proxy.
 * Docker picks the gateway by name when priorities are equal, and a gateway change breaks the open
 * connections of the proxy. Docker < 28 has no --gw-priority, so the second command connects without it.
 */
function dockerProxyNetworkConnectCommand(string $network): string
{
    $safe = escapeshellarg($network);

    return "docker network connect --gw-priority -1 {$safe} coolify-proxy >/dev/null 2>&1 || docker network connect {$safe} coolify-proxy >/dev/null 2>&1 || true";
}

function collectProxyDockerNetworksByServer(Server $server)
{
    if (! $server->isFunctional()) {
        return collect();
    }
    $proxyType = $server->proxyType();
    if (is_null($proxyType) || $proxyType === 'NONE') {
        return collect();
    }
    $networks = instant_remote_process([remoteCommandWithTimeout('docker inspect --format="{{json .NetworkSettings.Networks }}" coolify-proxy')], $server, false, timeout: 30);

    return collect($networks)->map(function ($network) {
        return collect(json_decode($network))->keys();
    })->flatten()->unique();
}
function collectDockerNetworksByServer(Server $server)
{
    $allNetworks = collect([]);
    if ($server->isSwarm()) {
        $networks = collect($server->swarmDockers)->map(function ($docker) {
            return $docker['network'];
        });
    } else {
        // Standalone networks
        $networks = collect($server->standaloneDockers)->map(function ($docker) {
            return $docker['network'];
        });
    }
    $allNetworks = $allNetworks->merge($networks);
    // Service networks
    foreach ($server->services()->get() as $service) {
        if ($service->isRunning()) {
            $networks->push($service->proxyNetworks());
        }
        $allNetworks->push($service->proxyNetworks());
    }
    // Docker compose based apps
    $docker_compose_apps = $server->dockerComposeBasedApplications();
    foreach ($docker_compose_apps as $app) {
        if ($app->isRunning()) {
            $networks->push($app->uuid);
        }
        $allNetworks->push($app->uuid);
    }
    // Docker compose based preview deployments
    $docker_compose_previews = $server->dockerComposeBasedPreviewDeployments();
    foreach ($docker_compose_previews as $preview) {
        if (! $preview->isRunning()) {
            continue;
        }
        $pullRequestId = $preview->pull_request_id;
        $applicationId = $preview->application_id;
        $application = Application::find($applicationId);
        if (! $application) {
            continue;
        }
        $network = "{$application->uuid}-{$pullRequestId}";
        $networks->push($network);
        $allNetworks->push($network);
    }
    $networks = collect($networks)->flatten()->unique()->filter(fn ($network) => isUsableDockerNetworkName($network));
    $allNetworks = $allNetworks->flatten()->unique()->filter(fn ($network) => isUsableDockerNetworkName($network));
    if ($server->isSwarm()) {
        if ($networks->count() === 0) {
            $networks = collect(['coolify-overlay']);
            $allNetworks = collect(['coolify-overlay']);
        }
    } else {
        if ($networks->count() === 0) {
            $networks = collect(['coolify']);
            $allNetworks = collect(['coolify']);
        }
    }

    return [
        'networks' => $networks,
        'allNetworks' => $allNetworks,
    ];
}
function connectProxyToNetworks(Server $server)
{
    if ($server->isSwarm()) {
        ['networks' => $networks] = collectDockerNetworksByServer($server);
        $commands = $networks->map(function ($network) {
            $safe = escapeshellarg($network);

            return [
                dockerNetworkEnsureCommand($network, overlay: true, quietCreate: true),
                dockerProxyNetworkConnectCommand($network),
                "echo 'Successfully connected coolify-proxy to {$safe} network.'",
            ];
        });

        return $commands->flatten();
    }

    return collect([
        'for network in $(docker inspect $(docker ps -a --filter label=coolify.managed=true --format "{{.ID}}") --format=\'{{range $network, $_ := .NetworkSettings.Networks}}{{println $network}}{{end}}\' 2>/dev/null | sort -u); do',
        '    if [ -z "$network" ] || [ "$network" = "bridge" ] || [ "$network" = "host" ] || [ "$network" = "none" ] || [ "$network" = "default" ]; then',
        '        continue',
        '    fi',
        '    if docker network inspect "$network" >/dev/null 2>&1; then',
        '        docker network connect --gw-priority -1 "$network" coolify-proxy >/dev/null 2>&1 || docker network connect "$network" coolify-proxy >/dev/null 2>&1 || true',
        '    fi',
        'done',
    ]);
}

/**
 * Ensures all required networks exist before docker compose up.
 * This must be called BEFORE docker compose up since the compose file declares networks as external.
 *
 * @param  Server  $server  The server to ensure networks on
 * @return Collection Commands to create networks if they don't exist
 */
function ensureProxyNetworksExist(Server $server)
{
    ['allNetworks' => $networks] = collectDockerNetworksByServer($server);

    $commands = $networks->map(function ($network) use ($server) {
        $safe = escapeshellarg($network);

        return [
            "echo 'Ensuring network {$safe} exists...'",
            $server->isSwarm()
                ? dockerNetworkEnsureCommand($network, overlay: true)
                : dockerProxyNetworkEnsureCommand($network),
        ];
    });

    return $commands->flatten();
}

function extractCustomProxyCommands(Server $server, string $existing_config): array
{
    $custom_commands = [];
    $proxy_type = $server->proxyType();

    if ($proxy_type !== ProxyTypes::TRAEFIK->value || empty($existing_config)) {
        return $custom_commands;
    }

    try {
        $yaml = withoutProxyComposeTags(Yaml::parse($existing_config, Yaml::PARSE_CUSTOM_TAGS));
        $existing_commands = data_get($yaml, 'services.traefik.command', []);

        if (empty($existing_commands) || ! is_array($existing_commands)) {
            return $custom_commands;
        }

        // Define default commands that Coolify generates
        $default_command_prefixes = [
            '--ping=',
            '--api.',
            '--entrypoints.http.address=',
            '--entrypoints.https.address=',
            '--entrypoints.http.http.encodequerysemicolons=',
            '--entryPoints.http.http2.maxConcurrentStreams=',
            '--entrypoints.https.http.encodequerysemicolons=',
            '--entryPoints.https.http2.maxConcurrentStreams=',
            '--entrypoints.https.http3',
            '--providers.file.',
            '--certificatesresolvers.',
            '--providers.docker',
            '--providers.swarm',
            '--log.level=',
            '--accesslog.',
        ];

        // Extract commands that don't match default prefixes (these are custom)
        foreach ($existing_commands as $command) {
            $is_default = false;
            foreach ($default_command_prefixes as $prefix) {
                if (str_starts_with($command, $prefix)) {
                    $is_default = true;
                    break;
                }
            }
            if (! $is_default) {
                $custom_commands[] = $command;
            }
        }
    } catch (Exception $e) {
        // If we can't parse the config, return empty array
        // Silently fail to avoid breaking the proxy regeneration
    }

    return $custom_commands;
}

/**
 * Removes the dashboard router labels that older Coolify versions generated for Traefik.
 * These labels route requests with the proxy container name as Host header to the Traefik API and dashboard.
 * Comments and formatting are kept. A router or label set that the user changed is not touched.
 */
function removeLegacyTraefikDashboardLabels(string $configuration): string
{
    $legacyLabels = [
        'traefik.enable=true',
        'traefik.http.routers.traefik.entrypoints=http',
        'traefik.http.routers.traefik.service=api@internal',
        'traefik.http.services.traefik.loadbalancer.server.port=8080',
    ];

    try {
        // Merge tags such as `!override` are kept in the text; the comparison below ignores them.
        $yaml = withoutProxyComposeTags(Yaml::parse($configuration, Yaml::PARSE_CUSTOM_TAGS));
    } catch (Throwable) {
        return $configuration;
    }

    $expected = $yaml;
    $changed = false;
    foreach (['services.traefik.labels', 'services.traefik.deploy.labels'] as $path) {
        $labels = data_get($yaml, $path);
        if (! is_array($labels) || ! array_is_list($labels) || array_filter($labels, 'is_string') !== $labels) {
            continue;
        }

        $traefikLabels = array_filter($labels, fn (string $label) => str_starts_with($label, 'traefik.'));
        if (! in_array('traefik.http.routers.traefik.service=api@internal', $traefikLabels, true) || array_diff($traefikLabels, $legacyLabels) !== []) {
            continue;
        }

        $newLabels = [];
        foreach ($labels as $label) {
            if ($label === 'traefik.enable=true') {
                $newLabels[] = 'traefik.enable=false';
            } elseif (! in_array($label, $legacyLabels, true)) {
                $newLabels[] = $label;
            }
        }
        data_set($expected, $path, $newLabels);
        $changed = true;
    }

    if (! $changed) {
        return $configuration;
    }

    // Edit only the lines of the traefik service, so equal labels of other services stay unchanged.
    $block = traefikServiceBlockRange($configuration);
    if ($block === null) {
        return $configuration;
    }
    [$start, $length] = $block;
    $traefikBlock = preg_replace('/^([ \t]*-[ \t]*([\'"]?))traefik\.enable=true(\2[ \t]*)(?=\R|\z)/m', '$1traefik.enable=false$3', substr($configuration, $start, $length));
    foreach (array_slice($legacyLabels, 1) as $label) {
        $traefikBlock = preg_replace('/^[ \t]*-[ \t]*([\'"]?)'.preg_quote($label, '/').'\1[ \t]*(?:\R|\z)/m', '', $traefikBlock);
    }
    $fixed = substr($configuration, 0, $start).$traefikBlock.substr($configuration, $start + $length);

    // Keep the original when the line edit also changed other parts of the file.
    try {
        return withoutProxyComposeTags(Yaml::parse($fixed, Yaml::PARSE_CUSTOM_TAGS)) === $expected ? $fixed : $configuration;
    } catch (Throwable) {
        return $configuration;
    }
}

/**
 * The byte offset and length of the `traefik` service block under the top-level `services` key,
 * or null when the block cannot be found in the text.
 *
 * @return array{0: int, 1: int}|null
 */
function traefikServiceBlockRange(string $configuration): ?array
{
    if (! preg_match('/^services:[ \t]*(?:#.*)?$/m', $configuration, $services, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $offset = $services[0][1] + strlen($services[0][0]);

    // The services are the lines with the indent of the first content line below `services:`.
    if (! preg_match('/^([ \t]+)[^\s#]/m', $configuration, $firstChild, PREG_OFFSET_CAPTURE, $offset)) {
        return null;
    }
    $indent = preg_quote($firstChild[1][0], '/');
    if (! preg_match('/^'.$indent.'([\'"]?)traefik\1:[ \t]*(?:#.*)?(?:\R|\z)/m', $configuration, $traefik, PREG_OFFSET_CAPTURE, $offset)) {
        return null;
    }
    $start = $traefik[0][1] + strlen($traefik[0][0]);

    // The block ends at the next content line that is not indented deeper than the service key.
    $end = preg_match('/^(?!'.$indent.'[ \t])(?=[ \t]*[^\s#])/m', $configuration, $next, PREG_OFFSET_CAPTURE, $start)
        ? $next[0][1]
        : strlen($configuration);

    return [$start, $end - $start];
}

/**
 * Saves the Traefik configuration without the legacy dashboard labels. The next proxy restart applies it.
 */
function removeLegacyTraefikDashboardExposure(Server $server): bool
{
    $configuration = $server->proxy->get('last_saved_proxy_configuration');
    if ($server->proxyType() !== ProxyTypes::TRAEFIK->value || ! is_string($configuration) || blank($configuration)) {
        return false;
    }

    $fixed = removeLegacyTraefikDashboardLabels($configuration);
    if ($fixed === $configuration) {
        return false;
    }

    // The running proxy still uses the old configuration, so the UI must ask for a restart.
    if (blank($server->proxy->get('last_applied_settings'))) {
        $server->proxy->last_applied_settings = md5(base64_encode($configuration));
    }
    $server->proxy->last_saved_proxy_configuration = $fixed;
    $server->proxy->last_saved_settings = md5(base64_encode($fixed));
    $server->save();

    Log::info('Removed legacy Traefik dashboard labels from the proxy configuration', ['server_id' => $server->id]);

    return true;
}

/**
 * Whether the generated Traefik and Caddy proxies serve HTTP/3 (QUIC on UDP 443). Off by default.
 */
function proxyHttp3Enabled(): bool
{
    return (bool) config('security.proxy.http3', false);
}

/**
 * Removes network exposure that older Coolify versions generated into the proxy configuration:
 * - outside development, the published Traefik API port (8080:8080) and --api.insecure=true (turned into --api.insecure=false);
 * - when HTTP/3 is disabled, the Traefik --entrypoints.https.http3 flag and the published 443:443/udp port (Traefik and Caddy).
 *
 * Comments and formatting are kept. Only the exact entries that Coolify generated are changed. A configuration where the
 * user changed the same setting (another mapping to the API port, extra HTTP/3 options) keeps that part unchanged, and
 * the original is returned when the line edit cannot be verified with a YAML round-trip.
 */
function removeLegacyInsecureProxySettings(string $configuration): string
{
    try {
        $yaml = Yaml::parse($configuration);
    } catch (Throwable) {
        return $configuration;
    }
    if (! is_array($yaml)) {
        return $configuration;
    }

    $isStringList = fn (mixed $value): bool => is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value;
    $removeLines = [];
    $replaceLines = [];
    $expected = $yaml;
    $http3 = proxyHttp3Enabled();

    foreach (['traefik', 'caddy'] as $service) {
        $ports = data_get($yaml, "services.{$service}.ports");
        $commands = data_get($yaml, "services.{$service}.command");
        if (! $isStringList($ports)) {
            continue;
        }
        $commands = $isStringList($commands) ? $commands : null;
        $newPorts = $ports;
        $newCommands = $commands;

        if ($service === 'traefik' && ! isDev()) {
            // Any other mapping to the API port is a user choice, so the API settings are left alone.
            $customApiPort = array_filter($ports, fn (string $port) => $port !== '8080:8080' && preg_match('/(?:^|:)8080(?:\/tcp)?$/', $port) === 1);
            if ($customApiPort === []) {
                $newPorts = array_values(array_diff($newPorts, ['8080:8080']));
                if ($newCommands !== null) {
                    $newCommands = array_map(fn (string $command) => $command === '--api.insecure=true' ? '--api.insecure=false' : $command, $newCommands);
                }
            }
        }

        if (! $http3) {
            // Extra HTTP/3 options (for example an advertised port) mean the user configured HTTP/3 on purpose.
            $customHttp3 = $newCommands !== null && array_filter($newCommands, fn (string $command) => str_starts_with($command, '--entrypoints.https.http3') && $command !== '--entrypoints.https.http3') !== [];
            if (! $customHttp3) {
                $newPorts = array_values(array_diff($newPorts, ['443:443/udp']));
                if ($newCommands !== null) {
                    $newCommands = array_values(array_diff($newCommands, ['--entrypoints.https.http3']));
                }
            }
        }

        if ($newPorts !== $ports) {
            data_set($expected, "services.{$service}.ports", $newPorts);
            $removeLines = [...$removeLines, ...array_diff($ports, $newPorts)];
        }
        if ($newCommands !== $commands) {
            data_set($expected, "services.{$service}.command", $newCommands);
            if (in_array('--api.insecure=true', $commands, true) && ! in_array('--api.insecure=true', $newCommands, true)) {
                $replaceLines['--api.insecure=true'] = '--api.insecure=false';
            }
            $removeLines = [...$removeLines, ...array_diff($commands, $newCommands, ['--api.insecure=true'])];
        }
    }

    if ($expected === $yaml) {
        return $configuration;
    }

    $fixed = $configuration;
    foreach ($replaceLines as $from => $to) {
        $fixed = preg_replace('/^([ \t]*-[ \t]*([\'"]?))'.preg_quote($from, '/').'(\2(?:[ \t]+#[^\r\n]*)?[ \t]*)(?=\R|\z)/m', '${1}'.$to.'${3}', $fixed);
    }
    foreach (array_unique($removeLines) as $line) {
        $fixed = preg_replace('/^[ \t]*-[ \t]*([\'"]?)'.preg_quote($line, '/').'\1(?:[ \t]+#[^\r\n]*)?[ \t]*(?:\R|\z)/m', '', $fixed);
    }

    // Keep the original when the line edit also changed other parts of the file.
    try {
        return is_string($fixed) && Yaml::parse($fixed) === $expected ? $fixed : $configuration;
    } catch (Throwable) {
        return $configuration;
    }
}

/**
 * Saves the proxy configuration without the legacy insecure settings (see removeLegacyInsecureProxySettings()).
 * The next proxy restart applies it.
 */
function removeLegacyInsecureProxyExposure(Server $server): bool
{
    // The cleanup depends on the environment and the security configuration.
    if (! app()->bound('config')) {
        return false;
    }
    $configuration = $server->proxy->get('last_saved_proxy_configuration');
    if (! in_array($server->proxyType(), [ProxyTypes::TRAEFIK->value, ProxyTypes::CADDY->value], true) || ! is_string($configuration) || blank($configuration)) {
        return false;
    }

    $fixed = removeLegacyInsecureProxySettings($configuration);
    if ($fixed === $configuration) {
        return false;
    }

    // The running proxy still uses the old configuration, so the UI must ask for a restart.
    if (blank($server->proxy->get('last_applied_settings'))) {
        $server->proxy->last_applied_settings = md5(base64_encode($configuration));
    }
    $server->proxy->last_saved_proxy_configuration = $fixed;
    $server->proxy->last_saved_settings = md5(base64_encode($fixed));
    $server->save();

    Log::info('Removed legacy insecure settings from the proxy configuration', ['server_id' => $server->id]);

    return true;
}

/**
 * Development only. Older dev builds wrote the dev data volume path (/var/lib/docker/volumes/<name>_coolify_data/_data)
 * into the proxy configuration of every server. Replace it with the path for this server (devHostDockerPath()):
 * /data/coolify on a dev KVM VM, the configured volume path on the testing-host server. The next proxy restart applies it.
 */
function replaceDevHostDockerProxyPaths(Server $server): bool
{
    if (! app()->bound('config') || ! isDev()) {
        return false;
    }
    $configuration = $server->proxy->get('last_saved_proxy_configuration');
    if (! is_string($configuration) || blank($configuration)) {
        return false;
    }

    $configuredVolume = preg_quote(basename(dirname(devDockerVolumeDataPath('constants.coolify.dev_data_volume', 'coolify_dev_coolify_data'))), '#');
    $pattern = "#/var/lib/docker/volumes/(?:[A-Za-z0-9][A-Za-z0-9_.-]*_coolify_data|{$configuredVolume})/_data(?=[/:'\"\\s]|$)#m";
    $fixed = preg_replace($pattern, devHostDockerPath($server, base_configuration_dir()), $configuration);
    if (! is_string($fixed) || $fixed === $configuration) {
        return false;
    }

    try {
        // The Caddy /traffic mount and the Traefik log rotation mount depend on the proxy type, so rebuild them.
        $fixed = applyTrafficAnalyticsToProxyConfiguration($server, $fixed);
    } catch (Throwable) {
        // Keep the plain path replacement for a configuration that is not a YAML mapping.
    }

    if (blank($server->proxy->get('last_applied_settings'))) {
        $server->proxy->last_applied_settings = md5(base64_encode($configuration));
    }
    $server->proxy->last_saved_proxy_configuration = $fixed;
    $server->proxy->last_saved_settings = md5(base64_encode($fixed));
    $server->save();

    Log::info('Replaced the development data volume path in the proxy configuration', ['server_id' => $server->id]);

    return true;
}

/**
 * TLS 1.2 cipher suites allowed on the generated proxies: ECDHE key exchange with AES-GCM only
 * (FIPS 140 friendly, no CBC, no CHACHA20-POLY1305, no static RSA key exchange).
 *
 * TLS 1.3 suites cannot be configured in Traefik or Caddy (Go's crypto/tls); they stay at the Go defaults
 * (TLS_AES_128_GCM_SHA256, TLS_AES_256_GCM_SHA384 and TLS_CHACHA20_POLY1305_SHA256).
 *
 * @return list<string>
 */
function proxyTlsCipherSuites(): array
{
    return [
        'TLS_ECDHE_ECDSA_WITH_AES_256_GCM_SHA384',
        'TLS_ECDHE_RSA_WITH_AES_256_GCM_SHA384',
        'TLS_ECDHE_ECDSA_WITH_AES_128_GCM_SHA256',
        'TLS_ECDHE_RSA_WITH_AES_128_GCM_SHA256',
    ];
}

/**
 * Name of the Traefik dynamic configuration file that holds the default TLS options.
 */
function traefikTlsOptionsFileName(): string
{
    return 'coolify-tls.yaml';
}

/**
 * Traefik dynamic configuration for the `default` TLS options, which every router without explicit
 * TLS options uses: TLS 1.2 minimum, ECDHE + AES-GCM cipher suites and NIST curves only.
 */
function traefikTlsOptionsConfiguration(): string
{
    $configuration = [
        'tls' => [
            'options' => [
                'default' => [
                    'minVersion' => 'VersionTLS12',
                    'cipherSuites' => proxyTlsCipherSuites(),
                    'curvePreferences' => ['CurveP521', 'CurveP384', 'CurveP256'],
                ],
            ],
        ],
    ];

    return "# This file is generated by Coolify and rewritten on every proxy start, do not edit it manually.\n".
        "# TLS 1.3 cipher suites are not configurable in Traefik; Go's defaults (AES-GCM and CHACHA20-POLY1305) apply.\n\n".
        Yaml::dump($configuration, 12, 2);
}

/**
 * Commands that write the default TLS options into the Traefik dynamic configuration directory.
 * The file provider watches the directory, so a running proxy picks the file up as well.
 *
 * @return list<string>
 */
function traefikTlsOptionsCommands(Server $server): array
{
    if ($server->proxyType() !== ProxyTypes::TRAEFIK->value) {
        return [];
    }

    $dynamicPath = rtrim($server->proxyPath(), '/').'/dynamic';
    $base64 = base64_encode(traefikTlsOptionsConfiguration());

    return [
        "mkdir -p $dynamicPath",
        "echo '$base64' | base64 -d | tee $dynamicPath/".traefikTlsOptionsFileName().' > /dev/null',
    ];
}

/**
 * HSTS max-age in seconds for HTTPS sites behind the generated proxies (default one year).
 */
function proxyHstsMaxAge(): int
{
    $default = 31536000;
    if (! function_exists('app') || ! app()->bound('config')) {
        return $default;
    }

    return (int) config('security.hsts.max_age_seconds', $default);
}

/**
 * Whether the HSTS policy of the generated proxies covers subdomains (default true).
 */
function proxyHstsIncludeSubdomains(): bool
{
    if (! function_exists('app') || ! app()->bound('config')) {
        return true;
    }

    return (bool) config('security.hsts.include_subdomains', true);
}

/**
 * Value of the Strict-Transport-Security response header. Preload is never requested.
 */
function proxyHstsHeaderValue(): string
{
    return 'max-age='.proxyHstsMaxAge().(proxyHstsIncludeSubdomains() ? '; includeSubDomains' : '');
}

/**
 * Name of the Traefik headers middleware that adds HSTS to HTTPS routers.
 */
function traefikHstsMiddlewareName(): string
{
    return 'coolify-hsts';
}

/**
 * Traefik headers middleware options for HSTS, keyed as in the dynamic configuration.
 *
 * @return array{stsSeconds: int, stsIncludeSubdomains: bool, stsPreload: bool}
 */
function traefikHstsMiddlewareOptions(): array
{
    return [
        'stsSeconds' => proxyHstsMaxAge(),
        'stsIncludeSubdomains' => proxyHstsIncludeSubdomains(),
        'stsPreload' => false,
    ];
}

/**
 * Docker labels that define the HSTS headers middleware for the Traefik docker/swarm provider.
 * Every container defines it with the same values, so Traefik merges the definitions.
 *
 * @return list<string>
 */
function traefikHstsMiddlewareLabels(): array
{
    $name = traefikHstsMiddlewareName();

    return collect(traefikHstsMiddlewareOptions())
        ->map(fn (int|bool $value, string $option) => "traefik.http.middlewares.{$name}.headers.{$option}=".(is_bool($value) ? ($value ? 'true' : 'false') : $value))
        ->values()
        ->all();
}

/**
 * caddy-docker-proxy labels for an HTTPS site.
 *
 * HSTS is sent on HTTPS only: a site that also serves plain HTTP gets a `protocol https` matcher.
 * The TLS policy (TLS 1.2/1.3, ECDHE + AES-GCM, NIST curves) is only added to HTTPS-only sites,
 * because Caddy rejects TLS connection policies on a site block that also listens on HTTP.
 *
 * @return list<string>
 */
function caddyHttpsHardeningLabels(int|string $loop, bool $alsoServesHttp): array
{
    $hsts = 'Strict-Transport-Security "'.proxyHstsHeaderValue().'"';

    if ($alsoServesHttp) {
        return [
            "caddy_{$loop}.@coolify_https.protocol=https",
            "caddy_{$loop}.header_1=@coolify_https {$hsts}",
        ];
    }

    return [
        "caddy_{$loop}.header_1={$hsts}",
        "caddy_{$loop}.tls.protocols=tls1.2 tls1.3",
        "caddy_{$loop}.tls.ciphers=".implode(' ', proxyTlsCipherSuites()),
        "caddy_{$loop}.tls.curves=secp521r1 secp384r1 secp256r1",
    ];
}

/**
 * Caddyfile lines with the same HTTPS hardening as caddyHttpsHardeningLabels(), for hand-written site blocks.
 *
 * @return list<string>
 */
function caddyHttpsHardeningDirectives(bool $alsoServesHttp): array
{
    $hsts = 'Strict-Transport-Security "'.proxyHstsHeaderValue().'"';

    if ($alsoServesHttp) {
        return [
            '@coolify_https protocol https',
            "header @coolify_https {$hsts}",
        ];
    }

    return [
        "header {$hsts}",
        'tls {',
        '    protocols tls1.2 tls1.3',
        '    ciphers '.implode(' ', proxyTlsCipherSuites()),
        '    curves secp521r1 secp384r1 secp256r1',
        '}',
    ];
}

function generateDefaultProxyConfiguration(Server $server, array $custom_commands = [])
{
    Log::info('Generating default proxy configuration', [
        'server_id' => $server->id,
        'server_name' => $server->name,
        'custom_commands_count' => count($custom_commands),
        'caller' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[1]['class'] ?? 'unknown',
    ]);

    $proxy_path = $server->proxyPath();
    $proxy_type = $server->proxyType();
    $http3 = proxyHttp3Enabled();

    if ($server->isSwarm()) {
        $networks = collect($server->swarmDockers)->map(function ($docker) {
            return $docker['network'];
        })->unique();
        if ($networks->count() === 0) {
            $networks = collect(['coolify-overlay']);
        }
    } else {
        $networks = collect($server->standaloneDockers)->map(function ($docker) {
            return $docker['network'];
        })->unique();
        if ($networks->count() === 0) {
            $networks = collect(['coolify']);
        }
    }

    $array_of_networks = collect([]);
    $filtered_networks = collect([]);
    $networks->map(function ($network) use ($array_of_networks, $filtered_networks) {
        if (isDockerPredefinedNetwork($network)) {
            return; // Predefined networks cannot be used in network configuration
        }

        $array_of_networks[$network] = [
            'external' => true,
        ];
        $filtered_networks->push($network);
    });
    if ($proxy_type === ProxyTypes::TRAEFIK->value) {
        $labels = [
            'traefik.enable=false',
            'coolify.managed=true',
            'coolify.proxy=true',
        ];
        $config = [
            'name' => 'coolify-proxy',
            'networks' => $array_of_networks->toArray(),
            'services' => [
                'traefik' => [
                    'container_name' => 'coolify-proxy',
                    'image' => 'traefik:v3.8',
                    'restart' => RESTART_MODE,
                    'extra_hosts' => [
                        'host.docker.internal:host-gateway',
                    ],
                    'networks' => $filtered_networks->toArray(),
                    'ports' => [
                        '80:80',
                        '443:443',
                        ...($http3 ? ['443:443/udp'] : []),
                    ],
                    'healthcheck' => [
                        'test' => 'wget -qO- http://localhost:80/ping || exit 1',
                        'interval' => '4s',
                        'timeout' => '2s',
                        'retries' => 5,
                    ],
                    'volumes' => [
                        '/var/run/docker.sock:/var/run/docker.sock:ro',

                    ],
                    'command' => [
                        '--ping=true',
                        '--ping.entrypoint=http',
                        '--api.dashboard=true',
                        '--entrypoints.http.address=:80',
                        '--entrypoints.https.address=:443',
                        '--entrypoints.http.http.encodequerysemicolons=true',
                        '--entryPoints.http.http2.maxConcurrentStreams=250',
                        '--entrypoints.https.http.encodequerysemicolons=true',
                        '--entryPoints.https.http2.maxConcurrentStreams=250',
                        ...($http3 ? ['--entrypoints.https.http3'] : []),
                        '--providers.file.directory=/traefik/dynamic/',
                        '--providers.file.watch=true',
                        '--certificatesresolvers.letsencrypt.acme.httpchallenge=true',
                        '--certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=http',
                        '--certificatesresolvers.letsencrypt.acme.storage=/traefik/acme.json',
                    ],
                    'labels' => $labels,
                ],
            ],
        ];
        if (isDev()) {
            // The insecure API/dashboard entrypoint (:8080) exists only in development, so only publish it there.
            $config['services']['traefik']['ports'][] = '8080:8080';
            $config['services']['traefik']['command'][] = '--api.insecure=true';
            $config['services']['traefik']['command'][] = '--log.level=debug';
            $config['services']['traefik']['command'][] = '--accesslog.bufferingsize=100';
        } else {
            $config['services']['traefik']['command'][] = '--api.insecure=false';
        }
        $config['services']['traefik']['volumes'][] = devHostDockerPath($server, $proxy_path).':/traefik';
        if ($server->isSwarm()) {
            data_forget($config, 'services.traefik.container_name');
            data_forget($config, 'services.traefik.restart');
            data_forget($config, 'services.traefik.labels');

            $config['services']['traefik']['command'][] = '--providers.swarm.endpoint=unix:///var/run/docker.sock';
            $config['services']['traefik']['command'][] = '--providers.swarm.exposedbydefault=false';
            $config['services']['traefik']['deploy'] = [
                'labels' => $labels,
                'placement' => [
                    'constraints' => [
                        'node.role==manager',
                    ],
                ],
            ];
        } else {
            $config['services']['traefik']['command'][] = '--providers.docker=true';
            $config['services']['traefik']['command'][] = '--providers.docker.exposedbydefault=false';
        }

        // Append custom commands (e.g., trustedIPs for Cloudflare)
        if (! empty($custom_commands)) {
            foreach ($custom_commands as $custom_command) {
                $config['services']['traefik']['command'][] = $custom_command;
            }
        }

    } elseif ($proxy_type === 'CADDY') {
        $config = [
            'networks' => $array_of_networks->toArray(),
            'services' => [
                'caddy' => [
                    'container_name' => 'coolify-proxy',
                    'image' => Server::RECOMMENDED_CADDY_PROXY_IMAGE,
                    'restart' => RESTART_MODE,
                    'extra_hosts' => [
                        'host.docker.internal:host-gateway',
                    ],
                    'environment' => [
                        'CADDY_DOCKER_POLLING_INTERVAL=5s',
                        'CADDY_DOCKER_CADDYFILE_PATH=/dynamic/Caddyfile',
                    ],
                    'networks' => $filtered_networks->toArray(),
                    'ports' => [
                        '80:80',
                        '443:443',
                        ...($http3 ? ['443:443/udp'] : []),
                    ],
                    'labels' => [
                        'coolify.managed=true',
                        'coolify.proxy=true',
                        ...($http3 ? [] : ['caddy.servers.protocols=h1 h2']),
                    ],
                    'volumes' => [
                        '/var/run/docker.sock:/var/run/docker.sock:ro',
                        devHostDockerPath($server, "{$proxy_path}/dynamic").':/dynamic',
                        devHostDockerPath($server, "{$proxy_path}/config").':/config',
                        devHostDockerPath($server, "{$proxy_path}/data").':/data',
                    ],
                ],
            ],
        ];
    } else {
        return null;
    }

    $config = applyTrafficAnalyticsToProxyConfigArray($server, $config);
    $config = applyDnsChallengeToProxyConfigArray($server, $config);
    $config = applyCloudflareTunnelToProxyConfigArray($server, $config);
    $config = Yaml::dump($config, 12, 2);
    SaveProxyConfiguration::run($server, $config);

    return $config;
}

function getExactTraefikVersionFromContainer(Server $server): ?string
{
    try {
        Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Checking for exact version");

        // Method A: Execute traefik version command (most reliable)
        $versionCommand = remoteCommandWithTimeout('docker exec coolify-proxy traefik version')." 2>/dev/null | grep -oP 'Version:\s+\K\d+\.\d+\.\d+'";
        Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Running: {$versionCommand}");

        $output = instant_remote_process([$versionCommand], $server, false, timeout: 30);

        if (! empty(trim($output))) {
            $version = trim($output);
            Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Detected exact version from command: {$version}");

            return $version;
        }

        // Method B: Try OCI label as fallback
        $labelCommand = "docker inspect coolify-proxy --format '{{index .Config.Labels \"org.opencontainers.image.version\"}}' 2>/dev/null";
        Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Trying OCI label");

        $label = instant_remote_process([$labelCommand], $server, false);

        if (! empty(trim($label))) {
            // Extract version number from label (might have 'v' prefix)
            if (preg_match('/(\d+\.\d+\.\d+)/', trim($label), $matches)) {
                Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Detected from OCI label: {$matches[1]}");

                return $matches[1];
            }
        }

        Log::debug("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Could not detect exact version");

        return null;
    } catch (Exception $e) {
        Log::error("getExactTraefikVersionFromContainer: Server '{$server->name}' (ID: {$server->id}) - Error: ".$e->getMessage());

        return null;
    }
}

function getTraefikVersionFromDockerCompose(Server $server): ?string
{
    try {
        Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Starting version detection");

        // Try to get exact version from running container (e.g., "3.6.0")
        $exactVersion = getExactTraefikVersionFromContainer($server);
        if ($exactVersion) {
            Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Using exact version: {$exactVersion}");

            return $exactVersion;
        }

        // Fallback: Check image tag (current method)
        Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Falling back to image tag detection");

        $containerName = 'coolify-proxy';
        $inspectCommand = "docker inspect {$containerName} --format '{{.Config.Image}}' 2>/dev/null";

        $image = instant_remote_process([$inspectCommand], $server, false);

        if (empty(trim($image))) {
            Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Container '{$containerName}' not found or not running");

            return null;
        }

        $image = trim($image);
        Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Running container image: {$image}");

        // Extract version from image string (e.g., "traefik:v3.6" or "traefik:3.6.0" or "traefik:latest")
        if (preg_match('/traefik:(v?\d+\.\d+(?:\.\d+)?|latest)/i', $image, $matches)) {
            Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Extracted version from image tag: {$matches[1]}");

            return $matches[1];
        }

        Log::debug("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Image format doesn't match expected pattern: {$image}");

        return null;
    } catch (Exception $e) {
        Log::error("getTraefikVersionFromDockerCompose: Server '{$server->name}' (ID: {$server->id}) - Error: ".$e->getMessage());

        return null;
    }
}

/**
 * Validation rule for an HTML page that Coolify sends to the proxy in one shell command
 * (see Server::PROXY_ERROR_PAGE_MAX_BYTES).
 */
function proxyPageSizeRule(string $name): Closure
{
    return function (string $attribute, mixed $value, Closure $fail) use ($name): void {
        if (strlen((string) $value) > Server::PROXY_ERROR_PAGE_MAX_BYTES) {
            $fail("The {$name} must not be larger than ".(Server::PROXY_ERROR_PAGE_MAX_BYTES / 1024).' KB.');
        }
    };
}
