<?php

namespace App\Services\Scrapers\Providers\Badseller;

use RuntimeException;

/**
 * Reads values from the state script of a Nuxt page without running it:
 *
 *   window.__NUXT__=(function(a,b){...return {data:[{product:{price:a}}]}}("1.00",null));
 *
 * Repeated values are function parameters, so the arguments at the end are read first.
 * Anything that is not a plain value throws, so a changed page never gives a wrong value.
 */
class ScriptValueReader
{
    /** @var array<string, mixed> Parameter name => value. */
    protected array $variables = ['true' => true, 'false' => false, 'null' => null];

    protected int $position = 0;

    protected string $text = '';

    public function __construct(protected string $script)
    {
        $start = strpos($script, '(function(');
        $end = strrpos($script, '}(');

        if ($start === false || $end === false || ! preg_match('/\G\(function\(([\w$,]*)\)/', $script, $match, 0, $start)) {
            throw new RuntimeException('The page has no readable state script.');
        }

        $names = $match[1] === '' ? [] : explode(',', $match[1]);
        // Read the arguments like a list. They end with "))".
        $values = $this->read('['.substr($script, $end + 2, (int) strrpos($script, '))') - $end - 2).']', 0);

        if (! is_array($values) || count($values) !== count($names)) {
            throw new RuntimeException('The state script has other parameters than arguments.');
        }

        $this->variables = [...$this->variables, ...array_combine($names, $values)];
    }

    /**
     * The object that follows a marker, such as "product:".
     *
     * @return array<string, mixed>
     */
    public function objectAfter(string $marker): array
    {
        $start = strpos($this->script, $marker.'{');
        $value = $start === false ? null : $this->read($this->script, $start + strlen($marker));

        if (! is_array($value)) {
            throw new RuntimeException("The state script has no \"$marker\" object.");
        }

        return $value;
    }

    protected function read(string $text, int $position): mixed
    {
        $this->text = $text;
        $this->position = $position;

        return $this->value();
    }

    protected function value(): mixed
    {
        $char = $this->text[$this->position] ?? '';

        return match (true) {
            $char === '{' => $this->members('}', withKeys: true),
            $char === '[' => $this->members(']', withKeys: false),
            $char === '"' => $this->string(),
            default => $this->word(),
        };
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function members(string $close, bool $withKeys): array
    {
        $this->position++;
        $members = [];

        while (($this->text[$this->position] ?? '') !== $close) {
            if ($withKeys) {
                $key = ($this->text[$this->position] ?? '') === '"' ? $this->string() : $this->take('/\G[\w$]+/');
                $this->take('/\G:/');
                $members[$key] = $this->value();
            } else {
                $members[] = $this->value();
            }

            if (($this->text[$this->position] ?? '') !== $close) {
                $this->take('/\G,/');
            }
        }

        $this->position++;

        return $members;
    }

    protected function string(): string
    {
        $value = json_decode($this->take('/\G"(?:[^"\\\\]|\\\\.)*+"/s'));

        return is_string($value) ? $value : throw new RuntimeException('The state script has an unreadable text.');
    }

    protected function word(): mixed
    {
        $word = $this->take('/\G(?:-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?|Array\(\d+\)|void 0|[A-Za-z_$][\w$]*)/');

        if (is_numeric($word)) {
            return $word + 0;
        }

        // An array that the script fills later. Its content is not needed.
        if ($word === 'void 0' || str_starts_with($word, 'Array(')) {
            return null;
        }

        return array_key_exists($word, $this->variables)
            ? $this->variables[$word]
            : throw new RuntimeException("The state script has an unknown name \"$word\".");
    }

    protected function take(string $pattern): string
    {
        if (preg_match($pattern, $this->text, $match, 0, $this->position) !== 1) {
            throw new RuntimeException('The state script has an unknown format at: '.substr($this->text, $this->position, 30));
        }

        $this->position += strlen($match[0]);

        return $match[0];
    }
}
