<?php

declare(strict_types=1);

/*
 * Class rules of docs/architecture.md and AGENTS.md, checked by PHPArkitect:
 *
 *   scripts/php.sh php vendor/bin/phparkitect check
 *
 * The code met every rule when the check was added, so there is no baseline: any
 * violation fails. The custom expressions live in tests/Architecture/.
 */

use App\Exception\ApiExceptionInterface;
use App\Tests\Architecture\ImplementAnAppInterface;
use App\Tests\Architecture\IsService;
use App\Tests\Architecture\NotDependOnImplementations;
use Arkitect\ClassSet;
use Arkitect\CLI\Config;
use Arkitect\Expression\ForClasses\HaveNameMatching;
use Arkitect\Expression\ForClasses\IsA;
use Arkitect\Expression\ForClasses\IsFinal;
use Arkitect\Expression\ForClasses\IsNotEnum;
use Arkitect\Expression\ForClasses\IsNotInterface;
use Arkitect\Expression\ForClasses\IsNotTrait;
use Arkitect\Expression\ForClasses\NotResideInOneOfTheseNamespacesExactly;
use Arkitect\Expression\ForClasses\NotResideInTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;
use Arkitect\Rules\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return static function (Config $config): void {
    $src = ClassSet::fromDir(__DIR__ . '/src');

    $rules = [
        Rule::allClasses()
            ->that(new ResideInOneOfTheseNamespaces('App\Service', 'App\Repository'))
            ->andThat(new IsNotInterface())
            ->andThat(new IsNotEnum())
            ->andThat(new IsNotTrait())
            ->should(new IsFinal())
            ->because('services and repositories are final (docs/architecture.md)'),

        Rule::allClasses()
            ->that(new ResideInOneOfTheseNamespaces('App\Service', 'App\Repository'))
            ->andThat(new IsNotInterface())
            ->andThat(new IsNotEnum())
            ->andThat(new IsNotTrait())
            ->andThat(new IsService())
            ->should(new ImplementAnAppInterface())
            ->because('every service and repository has an interface that tests mock; a stateless '
                . 'rule class with only static methods is exempt (docs/architecture.md)'),

        Rule::allClasses()
            ->that(new ResideInOneOfTheseNamespaces('App'))
            ->andThat(new NotResideInTheseNamespaces('App\Entity'))
            ->should(new NotDependOnImplementations())
            ->because('callers depend on the interface, not on the class (docs/architecture.md); '
                . 'entities name their repository class only in the Doctrine mapping, which Deptrac checks'),

        Rule::allClasses()
            ->that(new ResideInOneOfTheseNamespaces('App\Service'))
            ->should(new NotResideInOneOfTheseNamespacesExactly('App\Service'))
            ->because('services live in app/src/Service/<Area>/ (docs/architecture.md)'),

        Rule::allClasses()
            ->that(new HaveNameMatching('*Dto'))
            ->should(new ResideInOneOfTheseNamespaces('App\Dto'))
            ->because('app/src/Dto/ holds the request and response DTOs (docs/architecture.md)'),

        Rule::allClasses()
            ->that(new ResideInOneOfTheseNamespaces('App\Exception'))
            ->andThat(new IsNotInterface())
            ->andThat(new IsNotEnum())
            ->andThat(new IsNotTrait())
            ->should(new IsA(ApiExceptionInterface::class))
            ->andShould(new IsA(HttpExceptionInterface::class))
            ->because('app/src/Exception/ holds the API errors, which extend ApiHttpException or '
                . 'implement ApiExceptionInterface and HttpExceptionInterface (AGENTS.md, ADR 0006)'),
    ];

    $config->add($src, ...$rules);
};
