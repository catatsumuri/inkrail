<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Uri;
use Illuminate\Validation\Rule;
use LaravelLang\Routes\Helpers\Name;

class LocaleController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate(['locale' => ['required', Rule::in(config('articles.locales'))]]);
        $request->session()->put(Name::session(), $validated['locale']);

        // A `lang` query parameter overrides the session, so it must follow the new choice.
        $previous = Uri::of(url()->previous());

        return $previous->query()->has('lang')
            ? redirect()->to((string) $previous->withQuery(['lang' => $validated['locale']]))
            : back();
    }
}
