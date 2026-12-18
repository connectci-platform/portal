<?php

namespace Mih\Robo\Plugin\Commands;

use Robo\Tasks;

/**
 * Defines commands in the "jira" namespace.
 */
class JiraCommands extends Tasks {

  /**
   * GitHub search scopes, mapped to the Jira project their PRs belong to.
   */
  private const PR_SCOPES = [
    'org:connectci-platform' => 'D8',
    'repo:OSC/openondemand.org' => 'OO',
  ];

  /**
   * Priority sort order, most urgent first.
   */
  private const PRIORITY_RANK = [
    'Highest' => 0,
    'High' => 1,
    'Medium' => 2,
    'Low' => 3,
    'Lowest' => 4,
  ];

  /**
   * Number of acli comment lookups to run at once.
   */
  private const PARALLEL = 8;

  /**
   * List your open Jira tickets in the order you should work on them.
   *
   * Read-only: never changes Jira or GitHub. Uses whoever is logged in to
   * acli and gh.
   *
   * @command jira:triage
   * @description Rank your open D8/OO tickets: waiting on you, high priority, PR follow-up, status check.
   * @option projects Comma-separated Jira project keys.
   * @option all Also list To Do tickets with no open PR (Medium and below).
   * @option json Print JSON instead of text.
   */
  public function triage(array $opts = ['projects' => 'D8,OO', 'all' => FALSE, 'json' => FALSE]): int {
    foreach (['acli', 'gh'] as $bin) {
      if (trim(shell_exec("command -v $bin 2>/dev/null") ?? '') === '') {
        $this->yell("$bin is not installed or not on PATH.", 40, 'red');
        return 1;
      }
    }

    $projects = array_filter(array_map('trim', explode(',', strtoupper($opts['projects']))));
    $tickets = $this->fetchTickets($projects);
    if ($tickets === NULL) {
      $this->yell('Jira search failed. Is acli logged in? (acli jira auth status)', 40, 'red');
      return 1;
    }

    $me = $tickets ? $tickets[array_key_first($tickets)]['assignee'] : '';
    $warnings = [];

    $last = $this->fetchLastCommenters(array_keys($tickets));
    $prs = $this->fetchOpenPrs($projects, $warnings);

    foreach ($tickets as $key => &$t) {
      $t['last_commenter'] = $last[$key] ?? NULL;
      $t['others_last'] = $t['last_commenter'] !== NULL && $t['last_commenter'] !== '' && $t['last_commenter'] !== $me;
      $t['prs'] = $prs[$key] ?? [];
      if (!array_key_exists($key, $last)) {
        $warnings[] = "Could not read comments for $key.";
      }
    }
    unset($t);

    $tiers = $this->rank($tickets, (bool) $opts['all']);

    if ($opts['json']) {
      $this->output()->writeln(json_encode([
        'user' => $me,
        'projects' => $projects,
        'tiers' => $tiers,
        'warnings' => $warnings,
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      return 0;
    }

    $this->printText($me, $tiers, $warnings);
    return 0;
  }

  /**
   * Fetch open tickets assigned to the current acli user, keyed by issue key.
   */
  private function fetchTickets(array $projects): ?array {
    $jql = sprintf(
      'project in (%s) AND assignee = currentUser() AND statusCategory != Done ORDER BY key ASC',
      implode(', ', $projects)
    );
    $cmd = 'acli jira workitem search --jql ' . escapeshellarg($jql)
      . ' --fields ' . escapeshellarg('key,priority,status,summary,assignee')
      . ' --paginate --json 2>/dev/null';
    $decoded = json_decode(shell_exec($cmd) ?? '', TRUE);
    if (!is_array($decoded)) {
      return NULL;
    }

    $site = $this->jiraSite();
    $tickets = [];
    foreach ($decoded as $item) {
      $f = $item['fields'] ?? [];
      $key = $item['key'];
      $tickets[$key] = [
        'key' => $key,
        'summary' => $f['summary'] ?? '',
        'priority' => $f['priority']['name'] ?? 'Medium',
        'status' => $f['status']['name'] ?? '',
        'assignee' => $f['assignee']['displayName'] ?? '',
        'url' => $site ? "https://$site/browse/$key" : '',
      ];
    }
    return $tickets;
  }

  /**
   * The Jira site host acli is logged in to.
   */
  private function jiraSite(): string {
    $status = shell_exec('acli jira auth status 2>/dev/null') ?? '';
    return preg_match('/Site:\s*(\S+)/', $status, $m) ? $m[1] : '';
  }

  /**
   * Fetch the newest comment author for each ticket, several at a time.
   *
   * @return array<string, string>
   *   Issue key => author display name ('' when the ticket has no comments).
   *   Tickets whose lookup failed are left out.
   */
  private function fetchLastCommenters(array $keys): array {
    $results = [];
    $queue = $keys;
    $running = [];

    while ($queue || $running) {
      while ($queue && count($running) < self::PARALLEL) {
        $key = array_shift($queue);
        $cmd = 'acli jira workitem comment list --key ' . escapeshellarg($key)
          . ' --order -created --limit 1 --json';
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($proc)) {
          $running[$key] = [$proc, $pipes[1], ''];
          stream_set_blocking($pipes[1], FALSE);
        }
      }

      foreach ($running as $key => [$proc, $pipe, $buf]) {
        $running[$key][2] .= stream_get_contents($pipe);
        if (!proc_get_status($proc)['running']) {
          $running[$key][2] .= stream_get_contents($pipe);
          fclose($pipe);
          proc_close($proc);
          $decoded = json_decode($running[$key][2], TRUE);
          if (is_array($decoded) && isset($decoded['comments'])) {
            $results[$key] = $decoded['comments'][0]['author'] ?? '';
          }
          unset($running[$key]);
        }
      }
      if ($running) {
        usleep(50000);
      }
    }

    return $results;
  }

  /**
   * Fetch open PRs in each scope and map them to issue keys.
   *
   * A PR matches a ticket by head branch (md-NNNN or d8-NNNN) or by a title
   * starting with #NNNN. The project comes from the scope the PR was found in.
   *
   * @return array<string, array>
   *   Issue key => list of PRs.
   */
  private function fetchOpenPrs(array $projects, array &$warnings): array {
    $byKey = [];
    $query = 'query($q: String!, $cursor: String) { search(query: $q, type: ISSUE, first: 100, after: $cursor) {'
      . ' pageInfo { hasNextPage endCursor }'
      . ' nodes { ... on PullRequest { headRefName title url isDraft reviewDecision repository { nameWithOwner } } } } }';

    foreach (self::PR_SCOPES as $scope => $project) {
      if (!in_array($project, $projects, TRUE)) {
        continue;
      }
      $cursor = NULL;
      do {
        $cmd = 'gh api graphql -f query=' . escapeshellarg($query)
          . ' -f q=' . escapeshellarg("$scope is:pr is:open")
          . ($cursor ? ' -f cursor=' . escapeshellarg($cursor) : '')
          . ' 2>/dev/null';
        $decoded = json_decode(shell_exec($cmd) ?? '', TRUE);
        $search = $decoded['data']['search'] ?? NULL;
        if ($search === NULL) {
          $warnings[] = "Could not search PRs in $scope (check gh auth and repo access).";
          break;
        }

        foreach ($search['nodes'] as $pr) {
          $num = $this->issueNumber($pr['headRefName'] ?? '', $pr['title'] ?? '');
          if ($num === NULL) {
            continue;
          }
          $byKey["$project-$num"][] = [
            'repo' => $pr['repository']['nameWithOwner'],
            'url' => $pr['url'],
            'state' => $this->prState($pr),
          ];
        }

        $cursor = $search['pageInfo']['hasNextPage'] ? $search['pageInfo']['endCursor'] : NULL;
      } while ($cursor);
    }

    return $byKey;
  }

  /**
   * Pull the issue number from a branch name or PR title.
   */
  private function issueNumber(string $branch, string $title): ?string {
    if (preg_match('/^(?:md|d8)-(\d+)\b/i', $branch, $m)) {
      return $m[1];
    }
    if (preg_match('/^#(\d+)\b/', $title, $m)) {
      return $m[1];
    }
    return NULL;
  }

  /**
   * Short PR state label.
   */
  private function prState(array $pr): string {
    if (!empty($pr['isDraft'])) {
      return 'draft';
    }
    return match ($pr['reviewDecision'] ?? NULL) {
      'APPROVED' => 'approved',
      'CHANGES_REQUESTED' => 'changes requested',
      'REVIEW_REQUIRED' => 'review required',
      default => 'open',
    };
  }

  /**
   * Sort tickets into tiers.
   */
  private function rank(array $tickets, bool $all): array {
    $tiers = [
      'waiting' => [],
      'high' => [],
      'followup' => [],
      'status_check' => [],
      'backlog' => [],
    ];

    foreach ($tickets as $t) {
      $todo = strcasecmp($t['status'], 'To Do') === 0;
      $urgent = in_array($t['priority'], ['Highest', 'High'], TRUE);

      if ($todo && $t['others_last']) {
        $tiers['waiting'][] = $t;
      }
      elseif ($todo && $urgent) {
        $tiers['high'][] = $t;
      }
      elseif ($todo && $t['prs']) {
        $tiers['followup'][] = $t;
      }
      elseif (!$todo && $t['others_last']) {
        $tiers['status_check'][] = $t;
      }
      elseif ($todo) {
        $tiers['backlog'][] = $t;
      }
    }

    foreach ($tiers as &$list) {
      usort($list, fn($a, $b) =>
        [self::PRIORITY_RANK[$a['priority']] ?? 2, $this->keyNum($a['key'])]
        <=> [self::PRIORITY_RANK[$b['priority']] ?? 2, $this->keyNum($b['key'])]
      );
    }
    unset($list);

    $tiers['backlog_count'] = count($tiers['backlog']);
    if (!$all) {
      $tiers['backlog'] = [];
    }
    return $tiers;
  }

  /**
   * Numeric part of an issue key, for oldest-first sorting.
   */
  private function keyNum(string $key): int {
    return (int) substr($key, strrpos($key, '-') + 1);
  }

  /**
   * Print the tiers as plain text.
   */
  private function printText(string $me, array $tiers, array $warnings): void {
    $out = $this->output();
    $out->writeln("<info>Triage for $me</info>  (" . date('Y-m-d') . ')');

    $sections = [
      'waiting' => ['0. Waiting on you', 'To Do, someone else commented last'],
      'high' => ['1. High priority', 'To Do, Highest/High'],
      'followup' => ['2. Follow-up on open PR', 'To Do, Medium and below, with an open PR'],
      'status_check' => [
        '3. Status check',
        'Not To Do, but someone else commented last: does the status need switching?',
      ],
    ];
    if ($tiers['backlog']) {
      $sections['backlog'] = ['Backlog', 'To Do, Medium and below, no open PR'];
    }

    foreach ($sections as $tier => [$title, $help]) {
      $out->writeln('');
      $out->writeln("<comment>$title</comment>  <fg=gray>$help</>");
      if (!$tiers[$tier]) {
        $out->writeln('  (none)');
        continue;
      }
      foreach ($tiers[$tier] as $t) {
        $out->writeln(sprintf('  %-8s %-8s %-12s %s', $t['key'], $t['priority'], $t['status'], $t['summary']));
        $details = [];
        if ($t['last_commenter'] && $t['others_last']) {
          $details[] = 'last comment: ' . $t['last_commenter'];
        }
        foreach ($t['prs'] as $pr) {
          $details[] = $pr['repo'] . ' (' . $pr['state'] . ')';
        }
        if ($details) {
          $out->writeln('           ' . implode(' · ', $details));
        }
        if ($t['url']) {
          $out->writeln('           <fg=gray>' . $t['url'] . '</>');
        }
      }
    }

    $out->writeln('');
    if (!$tiers['backlog'] && $tiers['backlog_count']) {
      $out->writeln("<fg=gray>{$tiers['backlog_count']} more To Do tickets (Medium and below, no open PR). Use --all to list them.</>");
    }
    foreach ($warnings as $w) {
      $out->writeln("<error>⚠ $w</error>");
    }
  }

}
