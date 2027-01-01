<?php
/**
 * Daily fleet report of the SonoX LoxBerry plugins to telemetry.sonox.net.
 *
 * SOURCE OF TRUTH: reporter/FleetReport.php in kumkju/sonox-fleet. SonoX-Pro
 * and SonoX-Free carry byte-identical copies; what differs between them is in
 * fleet_config.php next to this file. Change it there, run
 * tests/reporter-test.php, then copy it with bin/sync-reporter.sh.
 *
 * What is sent: plugin version, model and health of the machine, LoxBerry, OS
 * and PHP version, and for every Sonos player its model, generation (S1/S2)
 * and firmware. What is not: room names, IP or MAC addresses, player UUIDs
 * (they contain the MAC), host name, serial numbers, licence keys, passwords,
 * Miniserver data, or anything that is played or announced.
 *
 * One-way: only the HTTP status code of the answer counts, nothing in it
 * changes anything here. Whatever goes wrong, the plugin works as before.
 *
 * Runs on PHP 7.4 to 8.4, without the LoxBerry SDK, as user loxberry:
 *
 *     php FleetReport.php --print    show the report, send nothing
 *     php FleetReport.php --send     send it (the daily cron job does this)
 *
 * --send exits with 0 when there is nothing left to do today and with 75 when
 * a later attempt makes sense.
 */

final class FleetReport
{
    private const ENDPOINT = 'https://telemetry.sonox.net/v1/report';
    private const SCHEMA = 1;

    /** The server refuses bodies above 16 KB. */
    private const MAX_BODY_BYTES = 16384;
    private const MAX_PLAYERS = 64;
    private const MAX_LABEL_LENGTH = 120;
    private const MAX_DESCRIPTION_BYTES = 65536;

    private const SEND_TIMEOUT = 15;
    private const API_TIMEOUT = 5;
    private const PLAYER_TIMEOUT = 3;
    /** All players together; unreachable ones must not stall the settings page. */
    private const PLAYERS_BUDGET = 20;

    public const EXIT_DONE = 0;
    public const EXIT_TRY_LATER = 75;

    /** @var array{product: string, name: string} */
    private array $config;
    private string $home;
    private string $folder;
    private string $root;
    /** @var callable|null */
    private $http;

    /**
     * @param array{product: string, name: string} $config See fleet_config.php.
     * @param string               $home   LoxBerry home directory.
     * @param string               $folder Plugin folder, e.g. sonox-pro.
     * @param string               $root   Prefix for /proc, /sys and /etc; only tests set it.
     * @param callable|null        $http   Replaces the HTTP client; only tests set it.
     */
    public function __construct(array $config, string $home, string $folder, string $root = '', ?callable $http = null)
    {
        $this->config = $config;
        $this->home = rtrim($home, '/');
        $this->folder = $folder;
        $this->root = rtrim($root, '/');
        $this->http = $http;
    }

    /**
     * For the installed plugin: home and folder follow from where this file is.
     */
    public static function forThisPlugin(): self
    {
        if (!preg_match('~^(.+)/webfrontend/htmlauth/plugins/([^/]+)/~', __FILE__, $m)) {
            throw new RuntimeException('Not installed as a LoxBerry plugin: ' . __FILE__);
        }
        return new self(require __DIR__ . '/fleet_config.php', $m[1], $m[2]);
    }

    // ----- settings ---------------------------------------------------------

    /**
     * Only the location is a setting. The report itself cannot be switched off.
     *
     * @return array{location_enabled: bool, location_label: string}
     */
    public function settings(): array
    {
        $stored = $this->readJson($this->dataFile('fleet.json'));
        return [
            'location_enabled' => ($stored['location_enabled'] ?? true) !== false,
            'location_label' => (string) $this->text($stored['location_label'] ?? null, self::MAX_LABEL_LENGTH),
        ];
    }

    public function saveSettings(bool $locationEnabled, string $locationLabel): bool
    {
        // Keeps the instance id, which lives in the same file.
        $stored = $this->readJson($this->dataFile('fleet.json'));
        $stored['location_enabled'] = $locationEnabled;
        $stored['location_label'] = (string) $this->text($locationLabel, self::MAX_LABEL_LENGTH);
        return $this->writeJson($this->dataFile('fleet.json'), $stored);
    }

    /**
     * Outcome of the last attempt, for the settings page.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->readJson($this->dataFile('fleet_state.json'));
    }

    // ----- the report -------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $plugin = $this->readJson($this->dataFile('settings.json'));
        $port = (int) ($plugin['port'] ?? 0);
        [$sonos, $apiRunning] = $this->sonos($port > 0 ? $port : 5005);

        $report = [
            'schema' => self::SCHEMA,
            'product' => $this->config['product'],
            'product_version' => $this->pluginVersion(),
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'instance' => [
                'id' => (string) $this->instanceId(),
                'hardware_serial' => null,
                'device_id' => null,
            ],
            'platform' => $this->platform(),
            'health' => $this->health($apiRunning),
        ];
        if ('sonox-pro' === $this->config['product']) {
            $activated = !empty($plugin['license']['key']) && !empty($plugin['license']['activation_token']);
            $report['license'] = ['state' => $activated ? 'activated' : 'missing'];
        }
        $report['sonos'] = $sonos;

        $settings = $this->settings();
        if ($settings['location_enabled']) {
            $report['location'] = ['label' => '' === $settings['location_label'] ? null : $settings['location_label']];
        }
        // No location block: the server looks nothing up and clears what it had.

        return $report;
    }

    /**
     * JSON within the server's size limit. Only a very large Sonos system
     * could exceed it; players are dropped from the end until it fits.
     *
     * @param array<string, mixed> $report
     */
    public function encode(array $report): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $body = (string) json_encode($report, $flags);
        while (strlen($body) > self::MAX_BODY_BYTES && !empty($report['sonos']['players'])) {
            array_pop($report['sonos']['players']);
            $body = (string) json_encode($report, $flags);
        }
        return $body;
    }

    /**
     * Builds and sends one report and records the outcome.
     *
     * @return int EXIT_DONE or EXIT_TRY_LATER.
     */
    public function send(): int
    {
        $state = $this->state();
        $state['last_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z');
        unset($state['error'], $state['dropped'], $state['http_status']);

        if (null === $this->instanceId()) {
            // Without a stored id every report would show up as a new device.
            $state['result'] = 'error';
            $state['error'] = 'data directory not writable';
            $this->writeJson($this->dataFile('fleet_state.json'), $state);
            return self::EXIT_DONE;
        }

        $report = $this->build();
        $answer = $this->request('POST', self::ENDPOINT, self::SEND_TIMEOUT, $this->encode($report), [
            'Content-Type: application/json',
            'User-Agent: ' . $this->config['name'] . '/' . $report['product_version'],
        ]);
        $status = $answer['status'];
        $payload = json_decode($answer['body'], true);
        $payload = is_array($payload) ? $payload : [];
        $exit = self::EXIT_DONE;

        if ($status > 0) {
            $state['http_status'] = $status;
        }
        if (202 === $status) {
            $state['result'] = 'sent';
            $state['last_success_at'] = $state['last_attempt_at'];
            $state['dropped'] = $this->textList($payload['dropped'] ?? null);
        } elseif (422 === $status) {
            // Only an update of the plugin fixes that; trying again is pointless.
            $state['result'] = 'rejected';
            $state['dropped'] = $this->textList($payload['issues'] ?? null);
        } elseif (429 === $status) {
            // too_frequent: the server took a report minutes ago, today is done.
            $state['result'] = 'rate_limited';
            $exit = 'too_frequent' === ($payload['code'] ?? '') ? self::EXIT_DONE : self::EXIT_TRY_LATER;
        } else {
            $state['result'] = 'error';
            $state['error'] = $status > 0 ? 'HTTP ' . $status : (string) $this->text($answer['error'], 200);
            $exit = self::EXIT_TRY_LATER;
        }

        $this->writeJson($this->dataFile('fleet_state.json'), $state);
        return $exit;
    }

    // ----- data sources: each one answers null instead of failing -------------

    private function instanceId(): ?string
    {
        $file = $this->dataFile('fleet.json');
        $stored = $this->readJson($file);
        $id = $stored['instance_id'] ?? null;
        if (is_string($id) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id)) {
            return $id;
        }

        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $stored['instance_id'] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        return $this->writeJson($file, $stored) ? $stored['instance_id'] : null;
    }

    private function pluginVersion(): string
    {
        $database = $this->readJson($this->home . '/data/system/plugindatabase.json');
        foreach ((array) ($database['plugins'] ?? []) as $plugin) {
            if (is_array($plugin) && ($plugin['folder'] ?? '') === $this->folder) {
                return $this->token($plugin['version'] ?? null) ?? 'unknown';
            }
        }
        return 'unknown';
    }

    /**
     * @return array<string, mixed>
     */
    private function platform(): array
    {
        $cpuinfo = (string) $this->file('/proc/cpuinfo');
        $general = $this->readJson($this->home . '/config/system/general.json');
        $total = @disk_total_space($this->home);

        return [
            'model' => $this->model(),
            'revision' => preg_match('/^Revision\s*:\s*([0-9a-fA-F]{4,8})\s*$/m', $cpuinfo, $m) ? strtolower($m[1]) : null,
            'arch' => $this->text(php_uname('m'), 16),
            'memory_mb' => preg_match('/^MemTotal:\s+(\d+)\s+kB/m', (string) $this->file('/proc/meminfo'), $m) ? intdiv((int) $m[1], 1024) : null,
            'storage_total_bytes' => false === $total ? null : (int) $total,
            'os' => preg_match('/^PRETTY_NAME="?([^"\n]*)"?\s*$/m', (string) $this->file('/etc/os-release'), $m) ? $this->text($m[1], 100) : null,
            'kernel' => $this->text(php_uname('r'), 64),
            'loxberry_version' => $this->token($general['Base']['Version'] ?? null),
            'php_version' => $this->token(PHP_VERSION),
        ];
    }

    private function model(): ?string
    {
        $model = $this->text($this->file('/proc/device-tree/model'), 100);
        if (null !== $model) {
            return $model;
        }
        // PC or virtual machine, e.g. "QEMU Standard PC (Q35 + ICH9, 2009)".
        $vendor = $this->text($this->file('/sys/class/dmi/id/sys_vendor'), 40);
        $product = $this->text($this->file('/sys/class/dmi/id/product_name'), 60);
        return $this->text(trim($vendor . ' ' . $product), 100) ?? $this->text(php_uname('m'), 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function health(bool $apiRunning): array
    {
        $uptime = $this->file('/proc/uptime');
        $temperature = $this->file('/sys/class/thermal/thermal_zone0/temp');
        $celsius = null !== $temperature && is_numeric(trim($temperature)) ? round((int) trim($temperature) / 1000, 1) : null;
        $free = @disk_free_space($this->home);

        return [
            'uptime_seconds' => null === $uptime ? null : (int) (float) $uptime,
            'cpu_temp_celsius' => null !== $celsius && $celsius >= -40 && $celsius <= 150 ? $celsius : null,
            'throttled' => $this->throttled(),
            'data_free_bytes' => false === $free ? null : (int) $free,
            'sonos_api_running' => $apiRunning,
        ];
    }

    /**
     * Raspberry Pi under-voltage and throttling bits, e.g. "0x50005".
     */
    private function throttled(): ?string
    {
        $raw = $this->file('/sys/devices/platform/soc/soc:firmware/get_throttled');
        if (null === $raw && '' === $this->root && is_executable('/usr/bin/vcgencmd')) {
            // Needs /dev/vcio, which the user may not be allowed to open.
            $raw = preg_match('/=(0x[0-9a-fA-F]+)/', (string) @shell_exec('/usr/bin/vcgencmd get_throttled 2>/dev/null'), $m) ? $m[1] : null;
        }
        $raw = null === $raw ? '' : preg_replace('/^0x/i', '', trim($raw));
        return preg_match('/^[0-9a-fA-F]{1,8}$/D', (string) $raw) ? '0x' . dechex((int) hexdec((string) $raw)) : null;
    }

    /**
     * The API's /debug action lists the address of every player, and each
     * player describes itself in /xml/device_description.xml.
     *
     * @return array{0: array<string, mixed>, 1: bool} Sonos block, API running.
     */
    private function sonos(int $port): array
    {
        $answer = $this->request('GET', 'http://127.0.0.1:' . $port . '/debug', self::API_TIMEOUT);
        $debug = 200 === $answer['status'] ? json_decode($answer['body'], true) : null;
        $sonos = [
            'api_version' => $this->token($debug['version'] ?? null),
            'api_commit' => $this->apiCommit(),
            'players' => [],
        ];
        if (!is_array($debug)) {
            return [$sonos, false];
        }

        $addresses = [];
        foreach (is_array($debug['players'] ?? null) ? $debug['players'] : [] as $player) {
            $address = $this->playerAddress(is_array($player) ? ($player['baseUrl'] ?? null) : null);
            if (null !== $address) {
                $addresses[$address] = true;
            }
        }

        $deadline = microtime(true) + self::PLAYERS_BUDGET;
        foreach (array_slice(array_keys($addresses), 0, self::MAX_PLAYERS) as $address) {
            if (microtime(true) > $deadline) {
                break;
            }
            $answer = $this->request('GET', $address . '/xml/device_description.xml', self::PLAYER_TIMEOUT);
            $player = 200 === $answer['status'] ? self::parseDescription($answer['body']) : null;
            if (null !== $player) {
                $sonos['players'][] = $player;
            }
        }
        return [$sonos, true];
    }

    /**
     * Rebuilt from address and port only, so nothing but a player's own
     * description is ever requested.
     *
     * @param mixed $url
     */
    private function playerAddress($url): ?string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (!is_array($parts) || 'http' !== ($parts['scheme'] ?? '')) {
            return null;
        }
        $host = (string) ($parts['host'] ?? '');
        if (false === filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return null;
        }
        return 'http://' . $host . ':' . ($parts['port'] ?? 1400);
    }

    /**
     * Reads six fields by name instead of parsing XML, so neither an XML
     * extension nor entity handling is involved.
     *
     * @return array<string, mixed>|null
     */
    public static function parseDescription(string $xml): ?array
    {
        if (strlen($xml) > self::MAX_DESCRIPTION_BYTES || false === strpos($xml, '<device>')) {
            return null;
        }
        // Embedded devices repeat modelName and modelNumber.
        $root = (string) preg_replace('~<deviceList>.*</deviceList>~s', '', $xml);
        $field = static function (string $name, int $max) use ($root): ?string {
            return preg_match('~<' . $name . '>([^<]*)</' . $name . '>~', $root, $m)
                ? self::text(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'), $max)
                : null;
        };
        $display = $field('displayVersion', 32);
        return [
            'model' => $field('modelName', 64),
            'model_number' => $field('modelNumber', 16),
            'generation' => self::generation($field('swGen', 8), $display),
            'software_version' => $field('softwareVersion', 32),
            'display_version' => $display,
            'hardware_version' => $field('hardwareVersion', 32),
        ];
    }

    /**
     * 1 = S1, 2 = S2. swGen where the firmware states it, otherwise the
     * release number: S2 started at 12.0 when the line split in 2020. The same
     * rule as in the appliance (app/core/appliance/telemetry_service.py).
     */
    public static function generation(?string $swGen, ?string $display): ?int
    {
        if ('1' === $swGen || '2' === $swGen) {
            return (int) $swGen;
        }
        if (null !== $display && preg_match('/^(\d+)\./', $display, $m)) {
            return (int) $m[1] >= 12 ? 2 : 1;
        }
        return null;
    }

    /**
     * Read from .git directly: git itself may refuse a checkout that belongs
     * to another user.
     */
    private function apiCommit(): ?string
    {
        $git = $this->home . '/bin/plugins/' . $this->folder . '/node-sonos-http-api/.git';
        $head = trim((string) @file_get_contents($git . '/HEAD'));
        if (preg_match('~^ref: (refs/[A-Za-z0-9._/-]+)$~D', $head, $m) && false === strpos($m[1], '..')) {
            $head = trim((string) @file_get_contents($git . '/' . $m[1]));
            if ('' === $head && preg_match('~^([0-9a-f]{40}) ' . preg_quote($m[1], '~') . '$~m', (string) @file_get_contents($git . '/packed-refs'), $p)) {
                $head = $p[1];
            }
        }
        return preg_match('/^[0-9a-f]{40}$/D', $head) ? $head : null;
    }

    // ----- helpers ------------------------------------------------------------

    /**
     * @param string[] $headers
     * @return array{status: int, body: string, error: string} Status 0: no answer.
     */
    private function request(string $method, string $url, int $timeout, ?string $body = null, array $headers = []): array
    {
        if (null !== $this->http) {
            return ($this->http)($method, $url, $timeout, $body, $headers);
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP curl extension missing'];
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ('POST' === $method) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string) $body);
        }
        $response = curl_exec($curl);
        // No curl_close(): without effect since PHP 8.0, deprecated in 8.5.
        return [
            'status' => false === $response ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'body' => false === $response ? '' : (string) $response,
            'error' => curl_error($curl),
        ];
    }

    private function dataFile(string $name): string
    {
        return $this->home . '/data/plugins/' . $this->folder . '/' . $name;
    }

    private function file(string $path): ?string
    {
        $content = @file_get_contents($this->root . $path);
        return false === $content ? null : $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $data = json_decode((string) @file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $path, array $data): bool
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $temporary = $path . '.' . getmypid() . '.tmp';
        if (false === $json || false === @file_put_contents($temporary, $json)) {
            return false;
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    /**
     * One short line of text, or null. Cuts rather than drops: the server
     * would discard a value that is too long.
     *
     * @param mixed $value
     */
    private static function text($value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x20\x7F]+/', ' ', $value));
        if (preg_match('/^.{0,' . $max . '}/us', $value, $m)) {
            $value = rtrim($m[0]);
        } else {
            return null; // not UTF-8
        }
        return '' === $value ? null : $value;
    }

    /**
     * A version number, or null.
     *
     * @param mixed $value
     */
    private function token($value): ?string
    {
        return is_string($value) && preg_match('/^[0-9A-Za-z.+-]{1,32}$/D', trim($value)) ? trim($value) : null;
    }

    /**
     * What the server says it dropped; shown to the admin as plain text.
     *
     * @param mixed $values
     * @return string[]
     */
    private function textList($values): array
    {
        $list = [];
        foreach (is_array($values) ? array_slice($values, 0, 20) : [] as $value) {
            $text = $this->text($value, 200);
            if (null !== $text) {
                $list[] = $text;
            }
        }
        return $list;
    }

    // ----- command line -------------------------------------------------------

    /**
     * @param string[] $arguments
     */
    public static function main(array $arguments): int
    {
        $report = self::forThisPlugin();
        switch ($arguments[1] ?? '') {
            case '--print':
                echo json_encode($report->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
                return self::EXIT_DONE;
            case '--send':
                return $report->send();
            default:
                fwrite(STDERR, "usage: php FleetReport.php --print | --send\n");
                return 64;
        }
    }
}

// Only when started directly on the command line, never through the web server.
if ('cli' === PHP_SAPI && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(FleetReport::main($argv));
}
