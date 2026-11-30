<?php

namespace Tests\Unit;

use App\GraphQL\Directives\BusinessWriteDirective;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\AST\ObjectTypeExtensionNode;
use GraphQL\Language\Parser;
use PHPUnit\Framework\TestCase;

class BusinessMutationCoverageTest extends TestCase
{
    public function test_all_business_mutations_are_fail_closed(): void
    {
        $mutations = [];
        foreach (glob(__DIR__.'/../../graphql/*.graphql') as $schema) {
            foreach (Parser::parse(file_get_contents($schema))->definitions as $definition) {
                if (($definition instanceof ObjectTypeDefinitionNode || $definition instanceof ObjectTypeExtensionNode)
                    && $definition->name->value === 'Mutation') {
                    foreach ($definition->fields as $field) {
                        $mutations[] = $field->name->value;
                    }
                }
            }
        }
        $authenticationMutations = ['login', 'logout'];
        $businessMutations = array_values(array_filter(
            $mutations,
            fn (string $name) => ! in_array($name, $authenticationMutations, true),
        ));

        $this->assertContains('login', $mutations);
        $this->assertContains('logout', $mutations);
        $this->assertNotEmpty($businessMutations);
        $this->assertFalse(BusinessWriteDirective::protects('Mutation', 'login'));
        $this->assertFalse(BusinessWriteDirective::protects('Mutation', 'logout'));
        $this->assertFalse(BusinessWriteDirective::protects('Query', 'orders'));

        foreach ($businessMutations as $mutation) {
            $this->assertTrue(
                BusinessWriteDirective::protects('Mutation', $mutation),
                "Mutation [$mutation] must remain protected by BusinessWriteGuard.",
            );
        }
    }
}
