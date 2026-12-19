<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Inertia;
use Inertia\Support\Header;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SharedTranslationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_translations_are_reused_for_the_same_locale(): void
    {
        app()->setLocale('ja');

        $this->get(route('home'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('lang'));

        $this->get(route('login'), [
            Header::INERTIA => 'true',
            Header::VERSION => Inertia::getVersion(),
            Header::EXCEPT_ONCE_PROPS => 'lang:ja',
        ])->assertOk()
            ->assertJsonMissingPath('props.lang')
            ->assertJsonPath('onceProps.lang:ja.prop', 'lang');

        app()->setLocale('en');

        $this->get(route('login'), [
            Header::INERTIA => 'true',
            Header::VERSION => Inertia::getVersion(),
            Header::EXCEPT_ONCE_PROPS => 'lang:ja',
        ])->assertOk()
            ->assertJsonStructure(['props' => ['lang']])
            ->assertJsonPath('onceProps.lang:en.prop', 'lang');
    }
}
