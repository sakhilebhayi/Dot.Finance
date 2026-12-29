<?php

namespace Tests\Unit\Shared;

use App\Support\Database\Guards;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rules of the books, said for MariaDB. That they really refuse is shown on a real MariaDB by the rest of the suite (mariadb.yml). */
class GuardsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function rules(): array
    {
        $no = "SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'no'";

        return [
            'never' => ["CREATE TRIGGER a BEFORE DELETE ON t BEGIN SELECT RAISE(ABORT, 'no'); END", "CREATE TRIGGER a BEFORE DELETE ON t FOR EACH ROW {$no}"],
            'only when a column really changed, letter for letter' => [
                "CREATE TRIGGER IF NOT EXISTS a BEFORE UPDATE OF x, y ON t BEGIN SELECT RAISE(ABORT, 'no'); END",
                "CREATE TRIGGER IF NOT EXISTS a BEFORE UPDATE ON t FOR EACH ROW IF (NOT (BINARY NEW.`x` <=> BINARY OLD.`x`) OR NOT (BINARY NEW.`y` <=> BINARY OLD.`y`)) THEN {$no}; END IF",
            ],
            'words are compared letter for letter' => [
                "CREATE TRIGGER a BEFORE INSERT ON t WHEN NEW.status NOT IN ('draft', 'sent') BEGIN SELECT RAISE(ABORT, 'no'); END",
                "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW IF (BINARY NEW.`status` NOT IN ('draft', 'sent')) THEN {$no}; END IF",
            ],
            'a currency is three capital letters' => [
                "CREATE TRIGGER a BEFORE INSERT ON t WHEN NOT (NEW.currency GLOB '[A-Z][A-Z][A-Z]') BEGIN SELECT RAISE(ABORT, 'no'); END",
                "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW IF (NOT (BINARY NEW.`currency` REGEXP '^[A-Z]{3}$')) THEN {$no}; END IF",
            ],
            'letters are counted, not bytes' => [
                "CREATE TRIGGER a BEFORE INSERT ON t WHEN length(NEW.code) > 9 BEGIN SELECT RAISE(ABORT, 'no'); END",
                "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW IF (char_length(NEW.`code`) > 9) THEN {$no}; END IF",
            ],
            'whoever is sealing the entry finishes first' => [
                "CREATE TRIGGER a BEFORE INSERT ON t WHEN (SELECT sealed_at FROM e WHERE id = NEW.e_id) IS NOT NULL BEGIN SELECT RAISE(ABORT, 'no'); END",
                "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW IF ((SELECT sealed_at FROM e WHERE id = NEW.`e_id` LOCK IN SHARE MODE) IS NOT NULL) THEN {$no}; END IF",
            ],
        ];
    }

    #[DataProvider('rules')]
    public function test_a_rule_says_the_same_on_mariadb(string $sqlite, string $mariaDb): void
    {
        $this->assertSame($mariaDb, Guards::forMariaDb($sqlite));
    }

    public function test_what_it_does_not_understand_is_refused_and_never_guessed(): void
    {
        foreach (['CREATE TRIGGER a AFTER INSERT ON t BEGIN UPDATE t SET x = 1; END', "CREATE TRIGGER a BEFORE INSERT ON t WHEN NEW.x || 'a' = 'b' BEGIN SELECT RAISE(ABORT, 'no'); END", "CREATE TRIGGER a BEFORE INSERT ON t WHEN NEW.x GLOB 'a*' BEGIN SELECT RAISE(ABORT, 'no'); END"] as $rule) {
            try {
                Guards::forMariaDb($rule);
                $this->fail($rule);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
