<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FrameworkQueryPatchTest extends TestCase
{
    use DatabaseTransactions;

    public function test_operator_like_relation_value_does_not_bypass_filter(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = 'patch-'.bin2hex(random_bytes(5));
        $selected = Role::create(['key' => $tag, 'name' => '!=', 'permissions' => []]);
        $other = Role::create(['key' => $tag.'-other', 'name' => $tag, 'permissions' => []]);
        $ids = [];
        foreach ([$selected, $other] as $i => $role) {
            $ids[] = User::create(['name' => $tag.$i, 'email' => $tag.$i.'@example.test', 'password' => 'QA-patch-only', 'role_id' => $role->id, 'status' => 'active'])->id;
        }
        $this->assertSame([$ids[0]], User::whereKey($ids)->whereRelation('role', 'name', '!=')->pluck('id')->all());
        $this->assertSame([$ids[1]], User::whereKey($ids)->whereRelation('role', 'name', '!=', '!=')->pluck('id')->all());
    }

    public function test_two_argument_where_not_binds_operator_like_input_as_value(): void
    {
        $query = DB::table('users')->whereNot('name', '<>');
        $this->assertSame(['<>'], $query->getBindings());
        $this->assertStringNotContainsString('is not null', strtolower($query->toSql()));
        $this->assertStringContainsString('= ?', $query->toSql());
    }

    public function test_two_argument_pivot_filter_binds_operator_like_input_as_value(): void
    {
        // Compile a relationship query without creating a table or executing SQL.
        $relation = (new User)->belongsToMany(Role::class, 'qa_compile_only_pivot', 'user_id', 'role_id')->wherePivot('label', '!=');
        $this->assertContains('!=', $relation->getQuery()->getBindings());
        $this->assertStringNotContainsString('is not null', strtolower($relation->toSql()));
        $this->assertStringContainsString('`qa_compile_only_pivot`.`label` = ?', $relation->toSql());
    }
}
