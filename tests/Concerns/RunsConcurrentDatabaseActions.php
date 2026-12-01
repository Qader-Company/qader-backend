<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

trait RunsConcurrentDatabaseActions
{
    /**
     * @param  array<callable(): mixed>  $actions
     * @return array<int, array{ok: bool, result?: mixed, exception?: string, message?: string}>
     */
    protected function runConcurrently(array $actions): array
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            throw new RuntimeException('The MySQL concurrency suite requires pcntl and Unix sockets.');
        }

        $children = [];

        foreach ($actions as $index => $action) {
            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($sockets === false) {
                throw new RuntimeException('Unable to create a synchronization socket pair.');
            }

            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork a concurrency test process.');
            }

            if ($pid === 0) {
                fclose($sockets[0]);
                DB::disconnect();
                fread($sockets[1], 1);

                try {
                    $payload = ['ok' => true, 'result' => $action()];
                } catch (Throwable $exception) {
                    $payload = [
                        'ok' => false,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ];
                }

                fwrite($sockets[1], serialize($payload));
                fclose($sockets[1]);
                exit(0);
            }

            fclose($sockets[1]);
            $children[$index] = ['pid' => $pid, 'socket' => $sockets[0]];
        }

        foreach ($children as $child) {
            fwrite($child['socket'], '1');
        }

        $results = [];
        foreach ($children as $index => $child) {
            $serialized = stream_get_contents($child['socket']);
            fclose($child['socket']);
            pcntl_waitpid($child['pid'], $status);

            if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0 || $serialized === false) {
                throw new RuntimeException('A concurrency test child process failed unexpectedly.');
            }

            $result = unserialize($serialized, ['allowed_classes' => false]);
            if (! is_array($result)) {
                throw new RuntimeException('A concurrency test child returned an invalid result.');
            }

            $results[$index] = $result;
        }

        DB::purge();

        ksort($results);

        return array_values($results);
    }
}
