<?php

return [
    // PHP versions offered in the UI (must be allowed by runtime.php.install.schema.json). 8.6 is opt-in: it never
    // becomes an implicit default and requires a capable agent (runtime.php86) and available packages.
    'php_versions' => ['8.1', '8.2', '8.3', '8.4', '8.5', '8.6'],
    'php_versions_opt_in' => ['8.6'],
    'default_php' => '8.4',

    // Releases where only some of those can be installed, keyed by the server's reported OS ("<id> <version>").
    // On Ubuntu 26.04 PHP 8.5 comes from Ubuntu's archive; opt-in PHP 8.6 comes from the authenticated, origin-pinned
    // Sury repository (the Ondřej Resolute index is empty). PHP 8.5 stays the implicit replacement/default.
    'php_versions_by_os' => [
        'ubuntu 26.04' => ['8.5', '8.6'],
    ],

    // Installed for every PHP version (php<v>-<ext>).
    'php_extensions' => ['bcmath', 'cli', 'curl', 'gd', 'igbinary', 'intl', 'mbstring', 'mysql', 'pgsql', 'readline', 'redis', 'soap', 'sqlite3', 'xml', 'zip'],

    // Node majors offered, pinned to exact releases (provision.apply wants full semver).
    'node_versions' => [
        '20' => env('FOREST_NODE_20', '20.20.2'),
        '22' => env('FOREST_NODE_22', '22.24.0'),
        '24' => env('FOREST_NODE_24', '24.24.0'),
        '26' => env('FOREST_NODE_26', '26.15.1'),
    ],
    'default_node' => '22',

    // Verified official Node tar.gz SHA-256 checksums per exact version and architecture (Node 26 opt-in).
    'node_sha256_by_arch' => [
        '26.15.1' => [
            'amd64' => env('FOREST_NODE_26_SHA256_AMD64', '1866b4e5a0116e006cdffd40c32980429760613406df18fa5e8900efd0a662cd'),
            'arm64' => env('FOREST_NODE_26_SHA256_ARM64', '445cbe20f8dd106dabd470c81bcb0f7758684dac81dc2b68dffcb8af6de927b5'),
        ],
    ],

    // Opt-in isolated toolchains per Node major. Node 26 ships npm 11.21.3 and no Corepack, so Forest installs and
    // pins npm 12.2.3 (with npx) and Corepack 0.37.0 for project-pinned pnpm/yarn under
    // /opt/forest/toolchains/node/<exact version>/bin. Existing majors (18–24) keep the global Node behaviour.
    'node_toolchains' => [
        '26' => [
            'npm_version' => env('FOREST_NPM_VERSION', '12.2.3'),
            'npm_sha256' => env('FOREST_NPM_SHA256', 'fa0711dd513fa1386bbad3962a292cb813461cb57dedf07d6eb7efe76dffe897'),
            'npm_integrity' => env('FOREST_NPM_INTEGRITY', 'sha512-ovmNRRe76Jvcp1E6iOePQ6H9Zr4XMOrqgfaeGNhtRvP3XSl2Lo/a9C1N5/jRlLLrsqCem/omgGdZHpZ5a6yn1Q=='),
            'corepack_version' => env('FOREST_COREPACK_VERSION', '0.37.0'),
            'corepack_sha256' => env('FOREST_COREPACK_SHA256', '6d6d915f2ff791d251248003ba839842735be525adec278f7058755c51f5ef60'),
            'corepack_integrity' => env('FOREST_COREPACK_INTEGRITY', 'sha512-UUwGVbTx7z3torUdJiXulXyhbU5T1KCpXamE5ol0COoO17+brpf26jy5ehZvG0Lo4tj2KRI1/c7oQkhYGWrTiw=='),
        ],
    ],

    // The control plane's own machine as a server: memory forest-ctl keeps for the control plane (forestcp.slice
    // MemoryMin), never allocatable to sites there. Must match the host's FOREST_CP_RESERVE_MB.
    'control_plane_reserve_mb' => (int) env('FOREST_CP_RESERVE_MB', 1536),

    'frankenphp' => [
        // The shared edge and rollback binary: FrankenPHP 1.13.6 embeds PHP 8.5. Never mutated by site selection.
        'version' => env('FOREST_FRANKENPHP_VERSION', '1.13.6'),
        // Explicit checksum override for any version or architecture (FOREST_FRANKENPHP_SHA256).
        'sha256' => env('FOREST_FRANKENPHP_SHA256'),
        // Verified GNU release checksums for the managed default release, per architecture. Applied only to the
        // configured version they belong to; an explicit FOREST_FRANKENPHP_SHA256 always wins.
        'sha256_by_arch' => [
            '1.13.6' => [
                'amd64' => '6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174',
                'arm64' => 'b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803',
            ],
        ],
        // Versioned, isolated executables for opt-in embedded PHP releases (installed under
        // /opt/forest/frankenphp/<version>/frankenphp). FrankenPHP 1.14.2 embeds PHP 8.6.1; its upstream GNU release
        // digests (amd64/arm64) were verified against the downloaded release bytes before pinning.
        'versioned' => [
            '8.6' => [
                'version' => '1.14.2',
                'sha256_by_arch' => [
                    'amd64' => '24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540',
                    'arm64' => '424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d',
                ],
            ],
        ],
    ],

    // Optional download mirrors for runtimes fetched over HTTPS during provisioning (air-gapped installs, a
    // caching proxy in front of GitHub / nodejs.org). Unset = the upstream release URLs.
    //   FOREST_FRANKENPHP_MIRROR  replaces https://github.com/php/frankenphp/releases/download
    //   FOREST_NODE_MIRROR        replaces https://nodejs.org/dist
    //   FOREST_NPM_MIRROR         replaces https://registry.npmjs.org (npm tarballs)
    //   FOREST_COREPACK_MIRROR    replaces https://registry.npmjs.org (Corepack tarballs)
    'mirrors' => [
        'frankenphp' => env('FOREST_FRANKENPHP_MIRROR'),
        'node' => env('FOREST_NODE_MIRROR'),
        'npm' => env('FOREST_NPM_MIRROR'),
        'corepack' => env('FOREST_COREPACK_MIRROR'),
    ],

    // Every server runs Docker (sites, compose stacks, functions and database containers).
    // Docker Engine from Docker's apt repository, at least min_version: the agent adds the repository (its key's fingerprint
    // checked), replaces an older Docker, and falls back to the distribution's docker.io only where Docker's repository
    // has no suite yet and that one is recent enough (provision.apply docker.min_version).
    'docker' => ['packages' => ['docker-ce', 'docker-ce-cli', 'containerd.io', 'docker-buildx-plugin', 'docker-compose-plugin'], 'service' => 'docker', 'min_version' => '28'],

    'base_packages' => ['acl', 'ca-certificates', 'curl', 'fail2ban', 'git', 'htop', 'jq', 'rsync', 'sqlite3', 'tcpdump', 'unattended-upgrades', 'unzip', 'zip'],

    // Unix user owning sites and receiving synced SSH keys.
    'unix_user' => 'forest',

    // Swap by RAM: first threshold (bytes) the machine is below wins; null = no managed swapfile.
    'swap' => [
        [2 * 1024 ** 3, 2048],
        [8 * 1024 ** 3, 4096],
        [PHP_INT_MAX, 0],
    ],

    'provision_timeout' => 1800,

    // Machine check before provisioning (docs/plans/MACHINE_CHECK.md): provision.inspect reports what is on the machine,
    // Servers\Domain\MachineCheck\DecisionEngine decides per component with these rules.
    'machine_check' => [
        'timeout' => 180,

        // Lowest versions Forest adopts or completes; an older Docker is replaced with Docker's (docker-ce). Compared with
        // version_compare on the upstream version (Debian epoch and revision stripped).
        'minimum_versions' => [
            'docker' => '28',
        ],

        // Docker package families: a missing piece is completed from the engine's own family (never mixed: Ubuntu's
        // docker-buildx overwrites the files of Docker's docker-buildx-plugin). `repo` must be an apt source for the
        // family's packages to be installable.
        'docker_families' => [
            'docker-ce' => ['label' => "Docker's repository", 'compose' => 'docker-compose-plugin', 'buildx' => 'docker-buildx-plugin', 'repo' => 'download.docker.com'],
            'docker.io' => ['label' => "Ubuntu's archive", 'compose' => 'docker-compose-v2', 'buildx' => 'docker-buildx', 'repo' => null],
        ],

        // Ports the edge needs on servers that serve HTTP (its admin API is a unix socket, no port).
        'edge_ports' => [80, 443],

        // Web servers that would take the edge's ports.
        'web_servers' => ['nginx' => 'nginx', 'apache2' => 'Apache'],
    ],

    // Health alerts (CheckServerHealth, from the agents' heartbeats): disk per mount, a disk filling within
    // forecast_hours (a line fitted to the last six hours), memory, CPU and load held for their window, a pending
    // reboot, and an agent older than the one shipped for agent_outdated_minutes.
    'health' => [
        'disk_warning_percent' => 80,
        'disk_critical_percent' => 90,
        // A disk alert needs the level to hold this long; every alert here resolves only this many points below its
        // threshold (load: 10% below), for clear_minutes for the sampled ones: no alert/recovery flapping.
        'disk_hold_minutes' => 5,
        'hysteresis_points' => 5,
        'clear_minutes' => 5,
        'forecast_hours' => 48,
        'memory_percent' => 90,
        'memory_minutes' => 10,
        'cpu_percent' => 90,
        'cpu_minutes' => 15,
        'load_per_cpu' => 2.0,
        'load_minutes' => 15,
        'agent_outdated_minutes' => 60,
    ],
];
