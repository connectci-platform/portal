<?php

namespace Mih\Robo\Traits;

/**
 * Shared helpers for commands that run on the host or inside DDEV.
 */
trait DdevEnvTrait {

  /**
   * Whether this command is running inside the DDEV web container.
   *
   * @return bool
   *   TRUE when inside the container.
   */
  protected function inContainer(): bool {
    return getenv('IS_DDEV_PROJECT') === 'true' || (bool) getenv('DDEV_PROJECT');
  }

  /**
   * Parse a simple KEY=VALUE env file.
   *
   * @param string $path
   *   The file path.
   *
   * @return array
   *   Values keyed by variable name.
   */
  protected function readEnvFile(string $path): array {
    $values = [];
    if (!is_readable($path)) {
      return $values;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
      if (!preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$/', $line, $m)) {
        continue;
      }
      $value = trim($m[2]);
      if (preg_match('/^(["\'])(.*)\1$/', $value, $q)) {
        $value = $q[2];
      }
      $values[$m[1]] = $value;
    }
    return $values;
  }

  /**
   * Names of the Cloudflare R2 environment variables.
   *
   * @return array
   *   The variable names.
   */
  protected function r2VarNames(): array {
    return [
      'R2_ACCESS_KEY_ID',
      'R2_SECRET_ACCESS_KEY',
      'R2_ENDPOINT',
      'R2_BUCKET',
    ];
  }

}
