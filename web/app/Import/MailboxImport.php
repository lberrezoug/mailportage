<?php

namespace App\Import;

use App\Exceptions\RuleBroken;
use App\Models\Transfer;
use App\Security\Audit;
use App\Security\ServerName;
use App\Services\Destination;
use App\Services\Migrations;
use Illuminate\Support\Facades\DB;

/**
 * Turns a file into mailboxes. Good lines are saved at once, the others are
 * listed with a reason. The file itself is never written anywhere.
 */
final class MailboxImport
{
    /** Cells that Excel has damaged: 1,23E+11, #NAME?, ##### */
    private const DAMAGED = '/^(\d+([.,]\d+)?E[+-]?\d+|#(NAME|NOM|REF|VALUE|VALEUR|N\/A|DIV\/0|NUM|NOMBRE)[?!]?|#{4,})$/i';

    public function __construct(private readonly CsvReader $reader, private readonly Migrations $migrations, private readonly Audit $audit) {}

    /** @return array{saved: int, issues: int} */
    public function run(Transfer $transfer, #[\SensitiveParameter] string $bytes): array
    {
        $required = ['source_email', 'dest_email'];
        foreach (['source' => $transfer->source_profile, 'dest' => $transfer->dest_profile] as $side => $profile) {
            if ($profile !== 'microsoft' && ! ($side === 'dest' && Destination::canCreate($transfer))) {
                $required[] = $side.'_password';
            }
        }
        $rows = $this->reader->read($bytes, $required);
        DB::connection('app')->table('import_issues')->where('transfer_id', $transfer->id)->delete();
        $seen = [];
        $saved = $issues = 0;
        foreach ($rows as $row) {
            [$codes, $other] = $this->line($transfer, $row, $seen, $mailbox);
            if ($codes === []) {
                $saved++;

                continue;
            }
            $issues++;
            $this->issue($transfer, $row, $codes, $other, $mailbox);
        }
        $this->audit->record('import.done', $transfer->id, ['saved' => $saved, 'issues' => $issues]);

        return ['saved' => $saved, 'issues' => $issues];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, int>  $seen
     * @return array{0: list<string>, 1: int|null}
     */
    private function line(Transfer $transfer, array $row, array &$seen, ?string &$mailbox): array
    {
        $mailbox = null;
        $blocking = [];
        $source = trim($row['source_email']);
        $dest = trim($row['dest_email']);
        $host = ServerName::normalise($row['source_host'] ?? '');
        $priority = trim($row['priority'] ?? '');
        if (isset($row['shifted'])) {
            $blocking[] = 'cells_shifted';
        }
        foreach ($row as $cell) {
            if (preg_match('/[\r\n]/', $cell) === 1) {
                return [['quote_not_closed'], null];
            }
        }
        $this->isAddress($source) || $blocking[] = 'source_address_invalid';
        $this->isAddress($dest) || $blocking[] = 'dest_address_invalid';
        $login = trim($row['source_user'] ?? '') ?: $source;
        preg_match('/^[^\p{C}]{1,320}$/u', $login) === 1 || $blocking[] = 'source_user_invalid';
        $host === '' || ServerName::valid($host) || $blocking[] = 'source_server_invalid';
        $priority === '' || preg_match('/^[1-9]\d{0,2}$/D', $priority) === 1 || $blocking[] = 'priority_invalid';
        $key = mb_strtolower($dest);
        if (isset($seen[$key])) {
            return [['dest_repeated', ...$blocking], $seen[$key]];
        }
        $seen[$key] = (int) $row['line'];
        if ($blocking === [] && strcasecmp($login, $dest) === 0 && ($host ?: $transfer->source_host) === $transfer->dest_host) {
            $blocking[] = 'same_mailbox';
        }
        if ($blocking !== []) {
            return [$blocking, null];
        }

        // From here only a password can be wrong: the mailbox and the other password are kept.
        $codes = $passwords = [];
        foreach (['source' => $transfer->source_profile, 'dest' => $transfer->dest_profile] as $side => $profile) {
            [$passwords[$side], $code] = self::password($profile, $row[$side.'_password'] ?? '');
            if ($code !== null && ! self::mayBeCreated($transfer, $side, $code)) {
                $codes[] = $side.'_'.$code;
            }
        }
        try {
            $mailbox = $this->migrations->saveMailbox($transfer, $login, $dest, $passwords['source'], $passwords['dest'], $host ?: null, (int) ($priority ?: 100))->id;
        } catch (RuleBroken $e) {
            return [[$e->getMessage()], null];
        }

        return [$codes, null];
    }

    /** An empty destination password is not a mistake when the mailbox can be created. */
    public static function mayBeCreated(Transfer $transfer, string $side, string $code): bool
    {
        return $side === 'dest' && $code === 'password_missing' && Destination::canCreate($transfer);
    }

    /** @return array{0: string|null, 1: string|null} usable password or null, and what is wrong with it */
    public static function password(string $profile, #[\SensitiveParameter] string $value): array
    {
        if ($profile === 'microsoft') {
            return [null, null]; // access is given once for the whole migration
        }
        if ($profile === 'google') {
            $value = (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value); // Google shows it in groups of four
        }

        return match (true) {
            $value === '' => [null, 'password_missing'],
            preg_match(self::DAMAGED, $value) === 1 => [null, 'password_damaged'],
            $profile === 'google' && preg_match('/^[a-z]{16}$/iD', $value) !== 1 => [null, 'not_an_app_password'],
            strlen($value) > 1000 || preg_match('/[\x00\r\n]/', $value) === 1 => [null, 'password_invalid'],
            default => [$value, null],
        };
    }

    private function isAddress(string $value): bool
    {
        return strlen($value) <= 320 && preg_match('/^[^\s@,;:<>()\[\]\\\\"\p{C}]+@([\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+[\p{L}\p{N}-]{2,}$/uD', $value) === 1;
    }

    /**
     * @param  array<string, string>  $row
     * @param  list<string>  $codes
     */
    private function issue(Transfer $transfer, array $row, array $codes, ?int $other, ?string $mailbox): void
    {
        // A shifted line may have a password in any cell: keep nothing of it.
        $show = array_intersect($codes, ['cells_shifted', 'quote_not_closed']) === [];
        $text = fn (string $name): string => $show ? mb_substr((string) preg_replace('/\p{C}/u', '', $row[$name] ?? ''), 0, 320) : '';
        DB::connection('app')->insert('insert into import_issues (tenant_id, transfer_id, mailbox_id, line, source_user, dest_user, source_host, codes, other_line)
            values (?, ?, ?, ?, ?, ?, ?, string_to_array(?, \',\'), ?)',
            [$transfer->tenant_id, $transfer->id, $mailbox, (int) $row['line'], $text('source_email'), $text('dest_email'), $text('source_host'), implode(',', $codes), $other]);
    }
}
