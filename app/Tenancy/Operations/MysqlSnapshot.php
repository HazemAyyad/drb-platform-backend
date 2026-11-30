<?php

namespace App\Tenancy\Operations;

use Symfony\Component\Process\Process;

class MysqlSnapshot
{
    public function export(array $profile, string $workspace): string
    {
        $flavor = config('tenant_operations.dump_flavor');
        if (! in_array($flavor, ['mysql', 'mariadb'], true)) {
            throw new OperationFailed('unsupported_snapshot_client');
        }
        $defaults = $this->defaults($profile, $workspace);
        $path = $workspace.'/database.sql';
        $arguments = [config('tenant_operations.dump_binary'), '--defaults-file='.$defaults,
            '--single-transaction', '--skip-lock-tables', '--skip-add-locks', '--no-tablespaces', '--hex-blob',
            ...($flavor === 'mysql' ? ['--set-gtid-purged=OFF', '--column-statistics=0'] : []), '--skip-comments', '--skip-dump-date',
            '--skip-triggers', '--routines=false', '--events=false',
            '--ignore-table='.$profile['database'].'._retail_platform_identity',
            '--result-file='.$path, $profile['database']];
        $process = $this->process($arguments);
        $this->execute($process);
        if (! is_file($path) || filesize($path) === 0) {
            throw new OperationFailed('empty_database_snapshot');
        }

        return $path;
    }

    protected function process(array $arguments): Process
    {
        return new Process($arguments);
    }

    public function restore(array $profile, string $workspace): void
    {
        $defaults = $this->defaults($profile, $workspace);
        $input = fopen($workspace.'/database.sql', 'rb');
        if (! $input) {
            throw new OperationFailed('database_snapshot_missing');
        }
        try {
            $process = new Process([config('tenant_operations.mysql_binary'), '--defaults-file='.$defaults,
                '--binary-mode=1', '--local-infile=0', '--database='.$profile['database']]);
            $process->setInput($input);
            $this->execute($process);
        } finally {
            fclose($input);
        }
    }

    private function execute(Process $process): void
    {
        $process->setTimeout(config('tenant_operations.process_timeout'));
        $process->disableOutput();
        if ($process->run() !== 0) {
            throw new OperationFailed('mysql_snapshot_process_failed');
        }
    }

    private function defaults(array $profile, string $workspace): string
    {
        $lines = ['[client]'];
        foreach (['host', 'port', 'username' => 'user', 'password'] as $key => $name) {
            $field = is_int($key) ? $name : $key;
            $value = str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], (string) $profile[$field]);
            $lines[] = $name.'="'.$value.'"';
        }
        $lines[] = 'protocol=tcp';
        $path = $workspace.'/client.cnf';
        if (file_put_contents($path, implode("\n", $lines)."\n") === false) {
            throw new OperationFailed('private_client_configuration_unavailable');
        }
        chmod($path, 0600);

        return $path;
    }
}
