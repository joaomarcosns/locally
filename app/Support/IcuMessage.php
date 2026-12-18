<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A small ICU MessageFormat reader: checks syntax and lists the variables a message uses.
 *
 * Covers simple arguments ({name}), formatted ones ({price, number}), and plural, selectordinal,
 * and select with nested messages, plus apostrophe quoting. It does not check format styles.
 */
final class IcuMessage
{
    private const COMPLEX_TYPES = ['plural', 'selectordinal', 'select'];

    private int $at = 0;

    /** @var array<string, true> */
    private array $arguments = [];

    private function __construct(private readonly string $text) {}

    /**
     * The variable names in order of first use, or an exception naming the syntax error.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function arguments(string $text): array
    {
        $reader = new self($text);
        $reader->message(nested: false);

        return array_keys($reader->arguments);
    }

    /** The syntax error in $text, or null when it is valid. */
    public static function error(string $text): ?string
    {
        try {
            self::arguments($text);

            return null;
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }

    private function message(bool $nested): void
    {
        $length = strlen($this->text);

        while ($this->at < $length) {
            $char = $this->text[$this->at];

            if ($char === "'") {
                $this->quote();
            } elseif ($char === '{') {
                $this->argument();
            } elseif ($char === '}') {
                if ($nested) {
                    return;
                }

                throw new InvalidArgumentException(__('A closing brace } has no opening brace.'));
            } else {
                $this->at++;
            }
        }

        if ($nested) {
            throw new InvalidArgumentException(__('A brace { is never closed.'));
        }
    }

    /** '' is a literal apostrophe; an apostrophe before { or } quotes text up to the next apostrophe. */
    private function quote(): void
    {
        $next = $this->text[$this->at + 1] ?? '';

        if ($next === "'") {
            $this->at += 2;
        } elseif ($next === '{' || $next === '}' || $next === '#' || $next === '|') {
            $end = strpos($this->text, "'", $this->at + 1);
            $this->at = $end === false ? strlen($this->text) : $end + 1;
        } else {
            $this->at++;
        }
    }

    private function argument(): void
    {
        $this->at++; // {
        $name = $this->word();

        if ($name === '') {
            throw new InvalidArgumentException(__('A variable needs a name, like {name}.'));
        }

        $this->arguments[$name] = true;

        if ($this->peek() === '}') {
            $this->at++;

            return;
        }

        if ($this->peek() === '') {
            throw new InvalidArgumentException(__('The variable :name is never closed.', ['name' => $name]));
        }

        $this->expect(',');
        $type = $this->word();

        if ($type === '') {
            throw new InvalidArgumentException(__('The variable :name needs a type after the comma.', ['name' => $name]));
        }

        if (in_array($type, self::COMPLEX_TYPES, true)) {
            $this->expect(',');
            $this->options($name, $type);

            return;
        }

        // Simple format such as {price, number} or {day, date, short}: style text up to the closing brace.
        $end = strpos($this->text, '}', $this->at);

        if ($end === false || str_contains(substr($this->text, $this->at, $end - $this->at), '{')) {
            throw new InvalidArgumentException(__('The variable :name is never closed.', ['name' => $name]));
        }

        $this->at = $end + 1;
    }

    private function options(string $name, string $type): void
    {
        $selectors = [];

        while (true) {
            $this->skipSpace();

            if ($this->peek() === '}') {
                $this->at++;
                break;
            }

            if ($this->peek() === '') {
                throw new InvalidArgumentException(__('The variable :name is never closed.', ['name' => $name]));
            }

            if ($type !== 'select' && str_starts_with(substr($this->text, $this->at), 'offset:')) {
                $this->at += 7;
                $this->word();

                continue;
            }

            $exact = $this->peek() === '=';
            $this->at += $exact ? 1 : 0;
            $selector = $this->word();

            if ($selector === '') {
                throw new InvalidArgumentException(__('Each option of :name needs a name, like one or other.', ['name' => $name]));
            }

            $selectors[] = ($exact ? '=' : '').$selector;
            $this->expect('{');
            $this->message(nested: true);
            $this->at++; // }
        }

        if (! in_array('other', $selectors, true)) {
            throw new InvalidArgumentException(__('The variable :name needs an "other" option.', ['name' => $name]));
        }
    }

    private function word(): string
    {
        $this->skipSpace();
        // No match also covers text that is not valid UTF-8: the variable then has no name.
        $word = preg_match('/\G[\p{L}\p{N}_-]*/u', $this->text, $match, 0, $this->at) === 1 ? $match[0] : '';
        $this->at += strlen($word);

        return $word;
    }

    private function expect(string $char): void
    {
        $this->skipSpace();

        if ($this->peek() !== $char) {
            throw new InvalidArgumentException(__('Expected ":char" in a variable.', ['char' => $char]));
        }

        $this->at++;
    }

    private function peek(): string
    {
        return $this->text[$this->at] ?? '';
    }

    private function skipSpace(): void
    {
        while (ctype_space($this->peek())) {
            $this->at++;
        }
    }
}
