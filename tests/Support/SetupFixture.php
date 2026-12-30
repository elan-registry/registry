<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use ZipArchive;

/**
 * A fake clone for scripts/setup.sh (#2924).
 *
 * It holds a temporary git repository with a copy of the setup scripts, local
 * download fixtures with a pins file that points at them, and a PATH that has
 * only stubs and links to the basic tools. So the script cannot reach a real
 * Docker, database or network.
 *
 * The stubs are in tests/fixtures/setup/stubs/.
 */
final class SetupFixture
{
    /** Real tools that the script and its callees need. Each gets a link. */
    private const REAL_TOOLS = [
        'bash', 'sh', 'env', 'git', 'cat', 'chmod', 'cut', 'dirname', 'basename', 'find', 'grep',
        'head', 'mkdir', 'mktemp', 'mv', 'od', 'sed', 'tail', 'tr',
    ];

    /** Tools that tests/fixtures/setup/stubs/tool replaces. */
    private const STUB_TOOLS = ['uname', 'id', 'sleep', 'node', 'npm', 'composer', 'php'];

    private const TIMEOUT_SECONDS = 60;

    /** The tools of all fixtures of this process. */
    private static ?string $sharedBin = null;

    public readonly string $root;
    public readonly string $repo;
    public readonly string $bin;
    public readonly string $state;
    public readonly string $downloads;
    private readonly string $home;
    private readonly string $sourceRoot;

    /** @var array<string, string> Pin name to value. */
    public array $pins = [];

    /** @param string $folder Folder name of the clone. Docker Compose names the project after it. */
    public function __construct(string $folder = 'repo')
    {
        $this->sourceRoot = dirname(__DIR__, 2);

        $base = sys_get_temp_dir() . '/setup-fixture-' . bin2hex(random_bytes(6));
        $this->makeDirectory($base);
        $this->root = (string) realpath($base);
        $this->repo = $this->root . '/' . $folder;
        $this->bin = $this->root . '/bin';
        $this->state = $this->root . '/state';
        $this->downloads = $this->root . '/downloads';
        $this->home = $this->root . '/home';
        foreach ([$this->repo, $this->bin, $this->state, $this->downloads, $this->home] as $directory) {
            $this->makeDirectory($directory);
        }

        $this->installTools();
        $this->makeRepository();
        $this->makeDownloads();
        $this->writePins();
    }

    public function remove(): void
    {
        $this->shell(['rm', '-rf', $this->root], sys_get_temp_dir());
    }

    // --- Running -------------------------------------------------------------

    /**
     * Run a script of the fake clone, with stdin closed and a clean environment.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment Adds to or replaces the defaults
     * @return array{status: int, out: string, err: string, all: string}
     */
    public function run(array $arguments = [], array $environment = [], string $script = 'scripts/setup.sh'): array
    {
        $environment += [
            'PATH' => $this->bin,
            'HOME' => $this->home,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'SETUP_STUB_STATE' => $this->state,
            'SETUP_REAL_CURL' => $this->findTool('curl'),
            'SETUP_PINS_FILE' => $this->root . '/pins.sh',
            'SETUP_EUID' => '1000',
            'SETUP_DOCKERENV_PATH' => $this->root . '/no-dockerenv',
            'SETUP_OS_RELEASE' => $this->root . '/osrelease',
        ];
        if (!is_file($this->root . '/osrelease')) {
            file_put_contents($this->root . '/osrelease', "6.8.0-generic\n");
        }

        return $this->process(
            array_merge([$this->bin . '/bash', $this->repo . '/' . $script], $arguments),
            $this->repo,
            $environment
        );
    }

    /**
     * Run a PHP helper of the fake clone on the PHP of the test run. The helper
     * uses the Composer autoloader of the real repository.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     * @return array{status: int, out: string, err: string, all: string}
     */
    public function runHelper(string $script, array $arguments, array $environment = []): array
    {
        if (!is_link($this->repo . '/vendor')) {
            symlink($this->sourceRoot . '/vendor', $this->repo . '/vendor');
        }

        return $this->process(
            [PHP_BINARY, "{$this->repo}/scripts/setup/{$script}", ...$arguments],
            $this->repo,
            $environment + ['PATH' => $this->bin]
        );
    }

    /** @return list<string> Each stub call, in order, as `<tool> <arguments>`. */
    public function calls(): array
    {
        $file = $this->state . '/calls.log';

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    public function clearCalls(): void
    {
        file_put_contents($this->state . '/calls.log', '');
    }

    // --- State ---------------------------------------------------------------

    /** Set a stub state file, for example `fail_up` or `dbstate_dev`. */
    public function set(string $name, string $value = ''): void
    {
        file_put_contents($this->state . '/' . $name, $value);
    }

    public function unset(string $name): void
    {
        if (is_file($this->state . '/' . $name)) {
            unlink($this->state . '/' . $name);
        }
    }

    public function stateContent(string $name): ?string
    {
        $file = $this->state . '/' . $name;

        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    public function write(string $path, string $content): void
    {
        $file = $this->repo . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $content);
    }

    public function read(string $path): string
    {
        $content = file_get_contents($this->repo . '/' . $path);
        if ($content === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }

        return $content;
    }

    public function exists(string $path): bool
    {
        return file_exists($this->repo . '/' . $path) || is_link($this->repo . '/' . $path);
    }

    public function removeTool(string ...$names): void
    {
        foreach ($names as $name) {
            unlink($this->bin . '/' . $name);
        }
    }

    public function addPreCommit(): void
    {
        $this->installStub('tool', $this->bin . '/pre-commit');
    }

    /**
     * Every path, mode and content of the clone and the home folder, which
     * includes the git config. Two equal snapshots show that nothing changed.
     *
     * @return array<string, string>
     */
    public function snapshot(): array
    {
        clearstatcache();
        $entries = [];
        foreach ([$this->repo, $this->home] as $top) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($top, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            /** @var \SplFileInfo $item */
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                $entries[substr($path, strlen($this->root))] = match (true) {
                    $item->isLink() => 'link ' . readlink($path),
                    $item->isDir() => sprintf('dir %o', $item->getPerms()),
                    default => sprintf('file %o %s', $item->getPerms(), hash_file('sha256', $path)),
                };
            }
        }
        ksort($entries);

        return $entries;
    }

    /** @param list<string> $arguments */
    public function git(array $arguments, ?string $directory = null): string
    {
        $git = $this->findTool('git');
        $result = $this->process(
            array_merge(
                [$git, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'init.defaultBranch=main'],
                $arguments
            ),
            $directory ?? $this->repo,
            ['PATH' => (string) getenv('PATH'), 'HOME' => $this->home, 'GIT_CONFIG_NOSYSTEM' => '1']
        );
        if ($result['status'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $result['all']);
        }

        return trim($result['out']);
    }

    // --- Downloads -----------------------------------------------------------

    /**
     * Build a zip in the download folder and return its SHA-256.
     *
     * @param array<string, string> $files    Entry name to content
     * @param array<string, string> $symlinks Entry name to link target
     */
    public function makeZip(string $name, array $files, array $symlinks = []): string
    {
        $path = $this->downloads . '/' . $name;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create {$path}.");
        }
        foreach ($files + $symlinks as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        foreach (array_keys($symlinks) as $entry) {
            $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();

        return (string) hash_file('sha256', $path);
    }

    /** @return array<string, string> The files of the UserSpice fixture zip. */
    public static function userSpiceFiles(string $version = '6.2.1'): array
    {
        return [
            'users/includes/user_spice_ver.php' => "<?php\n\$user_spice_ver = '{$version}';\n",
            'users/login.php' => "stock login\n",
            'users/lang/en-US.php' => "stock language\n",
            'users/init.php' => "stock init\n",
            'users/cron/stock_job.php' => "stock job\n",
            'z_us_root.php' => "stock root\n",
            'instructions.txt' => "stock instructions\n",
            'SECURITY.md' => "stock security\n",
            'usersc/includes/user_agreement.php' => "stock agreement\n",
            'install/index.php' => "web installer\n",
        ];
    }

    /** @return array<string, string> */
    public static function pluginFiles(string $plugin): array
    {
        $files = [
            "{$plugin}/install.php" => "install\n",
            "{$plugin}/activate.php" => "activate\n",
            "{$plugin}/plugin_info.php" => "info\n",
        ];
        if ($plugin === 'sendinblue') {
            $files["{$plugin}/override.RENAME.php"] = "override\n";
        }

        return $files;
    }

    /** Write the pins file again after a change of $this->pins. */
    public function writePins(): void
    {
        $lines = '';
        foreach ($this->pins as $name => $value) {
            $lines .= "{$name}='{$value}'\n";
        }
        file_put_contents($this->root . '/pins.sh', $lines);
    }

    private function makeDownloads(): void
    {
        $this->pins = [
            'USERSPICE_VERSION' => '6.2.1',
            'USERSPICE_URL' => "file://{$this->downloads}/userspice.zip",
            'USERSPICE_SHA256' => $this->makeZip('userspice.zip', self::userSpiceFiles()),
            'SENDINBLUE_URL' => "file://{$this->downloads}/sendinblue.zip",
            'SENDINBLUE_SHA256' => $this->makeZip('sendinblue.zip', self::pluginFiles('sendinblue')),
            'GETSETTINGS_URL' => "file://{$this->downloads}/getsettings.zip",
            'GETSETTINGS_SHA256' => $this->makeZip('getsettings.zip', self::pluginFiles('getsettings')),
        ];

        $source = $this->downloads . '/autoassignun';
        $this->makeDirectory($source);
        foreach (['install.php', 'activate.php', 'plugin_info.php'] as $file) {
            file_put_contents("{$source}/{$file}", "{$file}\n");
        }
        $this->git(['init', '--quiet'], $source);
        $this->git(['add', '-A'], $source);
        $this->git(['commit', '--quiet', '-m', 'plugin'], $source);
        $this->pins['AUTOASSIGNUN_REPO'] = $source;
        $this->pins['AUTOASSIGNUN_COMMIT'] = $this->git(['rev-parse', 'HEAD'], $source);
    }

    // --- Setup of the fake clone ---------------------------------------------

    private function makeRepository(): void
    {
        $files = [
            '.gitignore', 'scripts/setup.sh', 'scripts/setup-git-hooks.sh', 'scripts/provision-schema.sh',
        ];
        foreach (['scripts/lib/setup-*.sh', 'scripts/setup/*.php', '.githooks/*'] as $pattern) {
            foreach (glob($this->sourceRoot . '/' . $pattern) ?: [] as $file) {
                $files[] = substr($file, strlen($this->sourceRoot) + 1);
            }
        }
        foreach ($files as $file) {
            $content = file_get_contents($this->sourceRoot . '/' . $file);
            if ($content === false) {
                throw new RuntimeException("Cannot read {$file}.");
            }
            $this->write($file, $content);
            chmod($this->repo . '/' . $file, fileperms($this->sourceRoot . '/' . $file) & 0777);
        }
        // Tracked files that the UserSpice zip also has.
        $this->write('users/init.php', "project init\n");
        $this->write('z_us_root.php', "project root\n");

        $this->git(['init', '--quiet']);
        $this->git(['add', '-A']);
        $this->git(['add', '-f', 'users/init.php']);
        $this->git(['commit', '--quiet', '-m', 'fake clone']);
    }

    /**
     * Give this fixture links to the real tools and hard links to one set of
     * tool scripts. macOS checks each
     * new executable file when it first runs, so new copies for each test would
     * make the run many times slower.
     */
    private function installTools(): void
    {
        if (self::$sharedBin === null) {
            $shared = sys_get_temp_dir() . '/setup-fixture-bin-' . bin2hex(random_bytes(6));
            $this->makeDirectory($shared);
            $this->writeTools($shared);
            register_shutdown_function(static function () use ($shared): void {
                array_map(unlink(...), glob($shared . '/*') ?: []);
                rmdir($shared);
            });
            self::$sharedBin = $shared;
        }
        // Links, not `exec` scripts, so that each call starts one process fewer.
        foreach (self::REAL_TOOLS as $tool) {
            if (!symlink($this->findTool($tool), $this->bin . '/' . $tool)) {
                throw new RuntimeException("Cannot link the tool {$tool}.");
            }
        }
        foreach (glob(self::$sharedBin . '/*') ?: [] as $tool) {
            if (!link($tool, $this->bin . '/' . basename($tool))) {
                throw new RuntimeException("Cannot link the tool {$tool}.");
            }
        }
    }

    private function writeTools(string $bin): void
    {
        // An `rm` on PATH can be a safety shim that runs the next `rm` on PATH.
        // With only the fixture's PATH, that is this wrapper again, for ever. So
        // the shim keeps its place and gets a PATH where the next one is real.
        $rm = $this->findTool('rm');
        $this->writeExecutable("{$bin}/rm", "#!/bin/sh\nPATH='" . dirname($rm) . ":/bin:/usr/bin'\nexec '{$rm}' \"\$@\"\n");
        foreach (self::STUB_TOOLS as $tool) {
            $this->installStub('tool', "{$bin}/{$tool}");
        }
        $this->installStub('docker', "{$bin}/docker");
        $this->installStub('curl', "{$bin}/curl");

        // unzip runs on the PHP of the test run, not on the `php` stub.
        $unzip = (string) file_get_contents($this->sourceRoot . '/tests/fixtures/setup/stubs/unzip.php');
        $this->writeExecutable("{$bin}/unzip", '#!' . PHP_BINARY . "\n" . $unzip);

        // macOS and Linux do not both have the two checksum tools, so make both.
        $sha256sum = $this->findTool('sha256sum', false);
        $shasum = $this->findTool('shasum', false);
        $this->writeExecutable("{$bin}/sha256sum", $sha256sum !== ''
            ? "#!/bin/sh\nexec '{$sha256sum}' \"\$@\"\n"
            : "#!/bin/sh\nexec '{$shasum}' -a 256 \"\$@\"\n");
        $this->writeExecutable("{$bin}/shasum", $shasum !== ''
            ? "#!/bin/sh\nexec '{$shasum}' \"\$@\"\n"
            : "#!/bin/sh\nshift 2\nexec '{$sha256sum}' \"\$@\"\n");
    }

    private function installStub(string $stub, string $path): void
    {
        $content = file_get_contents($this->sourceRoot . '/tests/fixtures/setup/stubs/' . $stub);
        if ($content === false) {
            throw new RuntimeException("Cannot read the stub {$stub}.");
        }
        $this->writeExecutable($path, $content);
    }

    /** Add or replace one tool of this fixture only. */
    public function installExecutable(string $name, string $content): void
    {
        // The file can be a link to the shared tool. A write would change that one.
        if (is_file($this->bin . '/' . $name)) {
            unlink($this->bin . '/' . $name);
        }
        $this->writeExecutable($this->bin . '/' . $name, $content);
    }

    private function writeExecutable(string $path, string $content): void
    {
        file_put_contents($path, $content);
        chmod($path, 0755);
    }

    private function findTool(string $name, bool $required = true): string
    {
        // /bin/bash is 3.2 on macOS, the oldest version that the script supports.
        if ($name === 'bash') {
            return '/bin/bash';
        }
        foreach (explode(':', (string) getenv('PATH')) as $directory) {
            if (is_file("{$directory}/{$name}") && is_executable("{$directory}/{$name}")) {
                return "{$directory}/{$name}";
            }
        }
        if ($required) {
            throw new RuntimeException("The test needs the tool {$name}.");
        }

        return '';
    }

    private function makeDirectory(string $directory): void
    {
        if (!mkdir($directory, 0755, true)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }
    }

    /** @param list<string> $command */
    private function shell(array $command, string $directory): void
    {
        $this->process($command, $directory, ['PATH' => (string) getenv('PATH')]);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     * @return array{status: int, out: string, err: string, all: string}
     */
    private function process(array $command, string $directory, array $environment): array
    {
        // Files, not pipes: a large output cannot block the process.
        $outFile = (string) tempnam(sys_get_temp_dir(), 'out');
        $errFile = (string) tempnam(sys_get_temp_dir(), 'err');
        try {
            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
                $pipes,
                $directory,
                $environment
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start ' . implode(' ', $command));
            }
            fclose($pipes[0]);

            $deadline = microtime(true) + self::TIMEOUT_SECONDS;
            while (($status = proc_get_status($process))['running']) {
                if (microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException('Timeout: ' . implode(' ', $command));
                }
                usleep(5000);
            }
            proc_close($process);

            $out = (string) file_get_contents($outFile);
            $err = (string) file_get_contents($errFile);

            return ['status' => $status['exitcode'], 'out' => $out, 'err' => $err, 'all' => $out . $err];
        } finally {
            unlink($outFile);
            unlink($errFile);
        }
    }
}
