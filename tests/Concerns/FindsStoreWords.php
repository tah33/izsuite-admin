<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClassConstant;

/**
 * What a store says to its customers (Doc 19 section 19.4: App\Support\
 * StoreLanguage): every text of a __() or trans_choice() in the code and the
 * e-mails' views it speaks from, as it is written there in English - a
 * constant's too, and each of the texts a list of them holds.
 */
trait FindsStoreWords
{
    /** @return array<string, list<string>> each text, and where it is said */
    private function storeWords(): array
    {
        $words = [];

        foreach ($this->storeFiles() as $path) {
            $code = File::get($path);

            if (! preg_match('/\b(__|trans_choice)\(/', $code)) {
                continue;
            }

            $code = str_ends_with($path, '.blade.php') ? Blade::compileString($code) : $code;
            $tree = (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($code));

            foreach ((new NodeFinder)->findInstanceOf($tree, Node\Stmt\Class_::class) ?: [null] as $class) {
                foreach ((new NodeFinder)->findInstanceOf($class ?? $tree, Expr\FuncCall::class) as $call) {
                    if (! $call->name instanceof Node\Name || ! in_array($call->name->toString(), ['__', 'trans_choice'], true)) {
                        continue;
                    }

                    $said  = $this->textsOf($call->args[0]->value, $class?->namespacedName?->toString());
                    $where = Str::after(str_replace('\\', '/', $path), str_replace('\\', '/', base_path()).'/').':'.$call->getStartLine();
                    $this->assertNotSame([], $said, "What {$where} says cannot be read.");

                    foreach ($said as $text) {
                        $words[$text][] = $where;
                    }
                }
            }
        }

        ksort($words);

        return $words;
    }

    /** @return list<string> */
    private function storeFiles(): array
    {
        $folders = ['app/Http/Controllers/Api', 'app/Http/Middleware', 'app/Http/Requests/Api', 'app/Http/Resources/Ecommerce', 'app/Models/User', 'app/Services/Api/Ecommerce', 'app/Services/Api/Loyalty', 'app/Services/Files'];
        $files   = ['bootstrap/app.php', 'app/Mail/Store*.php', 'app/Support/EmailSentence.php', 'resources/views/emails/store-*.php', 'resources/views/emails/layouts/store*.php', 'resources/views/emails/partials/store-*.php'];

        return [
            ...collect($folders)->flatMap(fn (string $folder) => File::allFiles(base_path($folder)))->map(fn ($file) => $file->getPathname())->all(),
            ...collect($files)->flatMap(fn (string $pattern) => File::glob(base_path($pattern)))->all(),
        ];
    }

    /** The texts $said may be - the branches of a choice, a constant's text, those of a constant's list - within $class. */
    private function textsOf(Expr $said, ?string $class): array
    {
        return match (true) {
            $said instanceof String_                => [$said->value],
            $said instanceof Expr\Ternary           => [...($said->if ? $this->textsOf($said->if, $class) : []), ...$this->textsOf($said->else, $class)],
            $said instanceof Expr\BinaryOp\Coalesce => [...$this->textsOf($said->left, $class), ...$this->textsOf($said->right, $class)],
            $said instanceof Expr\Match_            => array_merge(...array_map(fn (Node\MatchArm $arm) => $this->textsOf($arm->body, $class), $said->arms)),
            $said instanceof Expr\ArrayDimFetch     => $this->textsOf($said->var, $class),
            $said instanceof Expr\ClassConstFetch   => array_values(array_filter((array) (new ReflectionClassConstant($said->class->toString() === 'self' ? $class : $said->class->toString(), $said->name->toString()))->getValue(), is_string(...))),
            default                                 => [],
        };
    }
}
