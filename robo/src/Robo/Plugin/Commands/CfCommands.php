<?php

namespace Mih\Robo\Plugin\Commands;

use Mih\Robo\Traits\DdevEnvTrait;
use Robo\Exception\TaskException;
use Robo\Tasks;

/**
 * Defines commands in the "cf" (Cloudflare R2) namespace.
 */
class CfCommands extends Tasks {

  use DdevEnvTrait;

  /**
   * Pull latest database backup from Cloudflare R2.
   *
   * @command cf:pulldb
   * @aliases gh:pulldb
   * @description Pulls the latest database backup from Cloudflare R2.
   */
  public function pulldb() {
    $this->assertR2Env();

    $this->say("Downloading latest database backup from Cloudflare R2...");

    if (!is_dir('backups') && !mkdir('backups', 0755, TRUE) && !is_dir('backups')) {
      throw new TaskException($this, "Could not create the backups directory.");
    }

    $tmp = 'backups/site.sql.gz.tmp';
    if (file_exists($tmp)) {
      unlink($tmp);
    }
    $this->r2Download('db/latest.sql.gz', $tmp);

    $gzip = $this->taskExec('gzip -t ' . escapeshellarg($tmp))->silent(TRUE)->printOutput(FALSE)->run();
    if (!$gzip->wasSuccessful()) {
      unlink($tmp);
      throw new TaskException($this, "Downloaded database is not a valid gzip file.");
    }

    $target = 'backups/site.sql.gz';
    if (file_exists($target)) {
      $old = '/tmp/site-' . $this->timestamp() . '.sql.gz';
      if (file_exists($old) || is_link($old)) {
        unlink($tmp);
        throw new TaskException($this, "Refusing to overwrite existing $old; try again in a minute.");
      }
      if (!rename($target, $old)) {
        // Rename fails across filesystems; copy and remove instead.
        if (!copy($target, $old) || !unlink($target)) {
          unlink($tmp);
          throw new TaskException($this, "Could not move the previous backup to $old.");
        }
      }
      chmod($old, 0600);
      $this->say("Previous backup moved to $old");
      if ($this->inContainer()) {
        $this->say("Note: this /tmp is inside the DDEV container and is cleared on ddev restart.");
      }
    }

    if (!rename($tmp, $target)) {
      throw new TaskException($this, "Could not move the downloaded database to $target.");
    }
    $this->say("✅ Database backup downloaded to $target");
  }

  /**
   * Pull latest files backup from Cloudflare R2.
   *
   * @command cf:pullfiles
   * @aliases gh:pullfiles
   * @description Pulls the latest files backup from Cloudflare R2.
   */
  public function pullfiles() {
    $files = 'web/sites/default/files';

    // Never overwrite a symlinked files directory; it may point elsewhere.
    if (is_link($files)) {
      $this->say("$files is a symlink; refusing to overwrite it. Remove the link first to pull fresh files.");
      return;
    }

    $this->assertR2Env();

    $this->say("Downloading latest files backup from Cloudflare R2...");

    if (!$this->inContainer()) {
      $tar = '/tmp/files-' . $this->timestamp() . '.tar.gz';
      $this->r2Download('files/latest.tar.gz', $tar);

      $import = $this->_exec('ddev import-files --source=' . escapeshellarg($tar) . ' --extract-path=files');
      if (!$import->wasSuccessful()) {
        $this->say("Kept the downloaded archive at $tar for debugging.");
        throw new TaskException($this, "ddev import-files failed.");
      }
      unlink($tar);
      $this->say("✅ Files imported into $files.");
      return;
    }

    $this->pullFilesInContainer($files);
  }

  /**
   * Download, extract and install the files backup inside the container.
   *
   * @param string $files
   *   The Drupal public files directory.
   */
  private function pullFilesInContainer(string $files): void {
    $dir = 'r2-download-tmp';
    $q_dir = escapeshellarg($dir);
    $q_files = escapeshellarg($files);
    $date = $this->timestamp();

    $this->_exec("rm -rf $q_dir");
    if (!mkdir($dir, 0755, TRUE) && !is_dir($dir)) {
      throw new TaskException($this, "Could not create the temporary directory $dir.");
    }

    try {
      $tar = "$dir/files.tar.gz";
      $this->r2Download('files/latest.tar.gz', $tar);

      $extract = $this->_exec('tar -xzf ' . escapeshellarg($tar) . " -C $q_dir");
      if (!$extract->wasSuccessful()) {
        throw new TaskException($this, "Failed to extract files backup.");
      }
      if (!is_dir("$dir/files")) {
        throw new TaskException($this, "Extracted files backup does not contain a files directory.");
      }

      $q_new = escapeshellarg("$dir/files");
      $aside = "/tmp/files-$date";

      // Move the old files directory aside. Inside DDEV the files directory is
      // a bind mount (upload_dirs) and cannot be moved, so fall back to
      // replacing its contents in place.
      $moved_aside = !file_exists($files)
        || $this->_exec("mv $q_files " . escapeshellarg($aside) . " 2>/dev/null")->wasSuccessful();

      if ($moved_aside) {
        if (file_exists($aside)) {
          $this->say("Old files moved to $aside");
        }
        if (!$this->_exec("mv $q_new $q_files")->wasSuccessful()) {
          throw new TaskException($this, "Failed to move extracted files into $files.");
        }
      }
      else {
        $this->say("$files cannot be moved (mount point); replacing its contents in place.");
        $clear = $this->_exec("find $q_files -mindepth 1 -delete 2>/dev/null || sudo find $q_files -mindepth 1 -delete");
        if (!$clear->wasSuccessful()) {
          throw new TaskException($this, "Could not clear $files.");
        }
        // Trailing "/." copies dotfiles such as .htaccess too.
        $copy = $this->_exec("cp -a $q_new/. $q_files/");
        if (!$copy->wasSuccessful()) {
          throw new TaskException($this, "Failed to copy extracted files into $files.");
        }
      }

      $this->say("✅ Files backup installed into $files.");
    }
    finally {
      $this->_exec("rm -rf $q_dir");
    }
  }

  /**
   * Make sure the R2 variables and the aws CLI are available.
   *
   * Only variable names are ever printed, never values.
   */
  private function assertR2Env(): void {
    $names = $this->r2VarNames();
    $hint = "Add them to .ddev/.env (gitignored) on the host, then run ddev restart.";

    if ($this->inContainer()) {
      $missing = [];
      foreach ($names as $name) {
        $value = getenv($name);
        if ($value === FALSE || $value === '') {
          $missing[] = $name;
        }
      }
      if ($missing) {
        throw new TaskException($this, "Missing R2 variables: " . implode(', ', $missing) . ". $hint");
      }
      $this->assertR2Endpoint((string) getenv('R2_ENDPOINT'));

      if (!$this->_exec('command -v aws >/dev/null 2>&1')->wasSuccessful()) {
        throw new TaskException($this, $this->awsMissingMessage());
      }
      return;
    }

    $env = $this->readEnvFile('.ddev/.env');
    $missing = [];
    foreach ($names as $name) {
      if (!isset($env[$name]) || $env[$name] === '') {
        $missing[] = $name;
      }
    }
    if ($missing) {
      throw new TaskException($this, "Missing R2 variables: " . implode(', ', $missing) . ". $hint");
    }
    $this->assertR2Endpoint($env['R2_ENDPOINT']);

    // Check that the running container actually has them (names only).
    $script = 'for v in ' . implode(' ', $names) . '; do [ -n "${!v:-}" ] || echo "$v"; done';
    $result = $this->taskExec('ddev exec ' . escapeshellarg($script) . ' </dev/null')
      ->silent(TRUE)
      ->printOutput(FALSE)
      ->run();
    if (!$result->wasSuccessful()) {
      throw new TaskException($this, "Could not reach the DDEV web container. Run ddev start.");
    }
    $absent = preg_split('/\s+/', trim($result->getMessage()), -1, PREG_SPLIT_NO_EMPTY);
    if ($absent) {
      throw new TaskException($this, "R2 variables are in .ddev/.env but not in the running container: " . implode(', ', $absent) . ". Run ddev restart.");
    }

    $aws = $this->taskExec('ddev exec ' . escapeshellarg('command -v aws >/dev/null') . ' </dev/null')
      ->silent(TRUE)
      ->printOutput(FALSE)
      ->run();
    if (!$aws->wasSuccessful()) {
      throw new TaskException($this, $this->awsMissingMessage());
    }
  }

  /**
   * Make sure R2_ENDPOINT is a bare https URL.
   *
   * @param string $endpoint
   *   The configured endpoint.
   */
  private function assertR2Endpoint(string $endpoint): void {
    if (!preg_match('#^https://[^\s/]+/?$#', $endpoint)) {
      throw new TaskException($this, "R2_ENDPOINT in .ddev/.env must look like https://<account-id>.r2.cloudflarestorage.com (no label, path or spaces). Fix it, then run ddev restart.");
    }
  }

  /**
   * Message shown when the aws CLI is missing from the container.
   *
   * @return string
   *   The message.
   */
  private function awsMissingMessage(): string {
    return "The aws CLI is not installed in the DDEV web container. Run ddev restart so webimage_extra_packages (awscli) is applied.";
  }

  /**
   * Download an object from R2 to a local file.
   *
   * All variable expansion happens inside the container so secrets never
   * appear on the host command line or in output.
   *
   * @param string $key
   *   The object key, a constant from our code.
   * @param string $dest
   *   The destination file path.
   */
  private function r2Download(string $key, string $dest): void {
    if (!preg_match('#^[a-z0-9/._-]+$#', $key)) {
      throw new TaskException($this, "Invalid R2 object key: $key");
    }

    $script = 'AWS_ACCESS_KEY_ID="$R2_ACCESS_KEY_ID" AWS_SECRET_ACCESS_KEY="$R2_SECRET_ACCESS_KEY"'
      . ' AWS_REQUEST_CHECKSUM_CALCULATION=when_required AWS_RESPONSE_CHECKSUM_VALIDATION=when_required'
      . ' aws s3 cp --only-show-errors --region auto --endpoint-url "$R2_ENDPOINT"'
      . ' "s3://$R2_BUCKET/' . $key . '" -';

    // Never write through a pre-existing file or symlink: $dest may be in a
    // shared /tmp.
    if (file_exists($dest) || is_link($dest)) {
      throw new TaskException($this, "Refusing to overwrite existing $dest.");
    }

    // Use umask 077 since backups hold personal data: owner-only access.
    if ($this->inContainer()) {
      $cmd = 'umask 077; bash -c ' . escapeshellarg($script) . ' > ' . escapeshellarg($dest);
    }
    else {
      $cmd = 'umask 077; ddev exec ' . escapeshellarg($script) . ' </dev/null > ' . escapeshellarg($dest);
    }

    $result = $this->_exec($cmd);
    if (!$result->wasSuccessful() || !is_file($dest) || filesize($dest) === 0) {
      if (file_exists($dest)) {
        unlink($dest);
      }
      throw new TaskException($this, "Download of $key from R2 failed. Either the R2_* values in .ddev/.env are wrong, or the object does not exist yet (check that the \"(A) Database to R2\" / \"(A) Files to R2\" workflow has succeeded on main).");
    }
  }

  /**
   * Timestamp used in backup file names.
   *
   * @return string
   *   The timestamp, e.g. 261201-14.30.05.
   */
  private function timestamp(): string {
    return date('ymd-H.i.s');
  }

}
