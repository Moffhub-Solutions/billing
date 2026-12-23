<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

/**
 * An in-memory SFTP drop with a simulated bank behind it. A pain.001 put in
 * `/outbox` is answered by the SandboxBank: its pain.002 appears in `/inbox`
 * as `pain002_{MsgId}.xml`, and a camt.053 for today is always listed as
 * `camt053_{date}.xml`. Files can be seeded for tests.
 */
final class SandboxSftpClient implements SftpClient
{
    /** @var array<string, string> */
    private array $files = [];

    private readonly SandboxBank $bank;

    public function __construct(string $account)
    {
        $this->bank = new SandboxBank($account);
    }

    public function put(string $path, string $contents): void
    {
        $this->files[$path] = $contents;

        if (str_contains($path, '/outbox/') && preg_match('~<MsgId>([^<]+)</MsgId>~', $contents, $match) === 1) {
            $answer = $this->bank->send('POST', '/payments', $contents);

            if ($answer->successful()) {
                $this->files['/inbox/pain002_'.$match[1].'.xml'] = $answer->body;
            }
        }
    }

    public function list(string $directory): array
    {
        $prefix = rtrim($directory, '/').'/';
        $names = [];

        foreach (array_keys($this->files) as $path) {
            if (str_starts_with($path, $prefix)) {
                $names[] = substr($path, strlen($prefix));
            }
        }

        if ($prefix === '/inbox/') {
            $names[] = 'camt053_'.gmdate('Y-m-d').'.xml';
        }

        sort($names);

        return array_values(array_unique($names));
    }

    public function get(string $path): ?string
    {
        if (isset($this->files[$path])) {
            return $this->files[$path];
        }

        if (preg_match('~/camt053_(\d{4}-\d{2}-\d{2})\.xml$~', $path, $match) === 1) {
            return $this->bank->send('GET', '/statements', '', [], ['from' => $match[1], 'to' => $match[1]])->body;
        }

        return null;
    }
}
