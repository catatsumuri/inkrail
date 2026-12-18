<?php

namespace App\Actions;

use App\Models\Article;
use App\Support\ArticleEyecatch;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ValidateArticle
{
    /** @return array<string, mixed> */
    public function __invoke(Request $request, ?Article $article = null): array
    {
        if ($article?->isSandbox() || ($article === null && $request->input('namespace') === 'sandbox')) {
            $input = $request->validate([
                'edit_version' => [$article === null ? 'sometimes' : 'required', 'integer', 'min:0'],
                'title' => ['required', 'string', 'max:255'],
                'content' => ['nullable', 'string'],
                'translations' => ['prohibited'],
                'is_published' => ['sometimes', Rule::in([false, 0, '0'])],
                'published_at' => ['prohibited'],
                'namespace_id' => ['prohibited'],
                'namespace' => $article === null ? ['required', 'in:sandbox'] : ['prohibited'],
                'eyecatch' => ['prohibited'],
            ]);

            return ['is_published' => false, 'published_at' => null, 'translations' => ['ja' => ['title' => $input['title'], 'content' => $input['content'] ?? '']]];
        }
        $validated = $request->validate([
            'edit_version' => [$article === null ? 'sometimes' : 'required', 'integer', 'min:0'],
            'title' => ['required_without:translations', 'string', 'max:255'],
            'translations' => ['sometimes', 'required', 'array:'.implode(',', config('articles.locales'))],
            'translations.*' => ['array:title,content'],
            'translations.*.title' => ['nullable', 'string', 'max:255'],
            'translations.*.content' => ['nullable', 'string'],
            'content' => ['nullable', 'string'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique(Article::class, 'slug')->ignore($article)],
            'topics' => ['sometimes', 'array', 'list', 'max:5'],
            'eyecatch' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:'.ArticleEyecatch::PATTERN],
            'topics.*' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'published_at' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i'],
            'is_published' => ['sometimes', 'boolean', ...($request->user()->is_sandbox ? [Rule::in([false, 0, '0'])] : [])],
        ]);

        $attributes = [
            'is_published' => $request->has('is_published') ? $request->boolean('is_published') : ($article->is_published ?? false),
        ];

        if (array_key_exists('published_at', $validated)) {
            $attributes['published_at'] = ! $attributes['is_published'] ? null : (
                $validated['published_at'] !== null
                    ? $this->publicationTimeUtc($validated['published_at'], $article?->published_at)
                    : ($article?->published_at !== null && ! $article->published_at->isFuture() ? $article->published_at : now())
            );
        }

        if (array_key_exists('translations', $validated)) {
            $translations = [];
            foreach ($validated['translations'] as $locale => $translation) {
                $title = trim($translation['title'] ?? '');
                $content = $translation['content'] ?? '';
                if ($title === '' && trim($content) === '') {
                    if ($article?->translations->contains('locale', $locale)) {
                        throw ValidationException::withMessages(["translations.$locale.title" => __('validation.required', ['attribute' => __('Title')])]);
                    }

                    continue;
                }
                if ($title === '') {
                    throw ValidationException::withMessages(["translations.$locale.title" => __('validation.required', ['attribute' => __('Title')])]);
                }
                $translations[$locale] = ['title' => $title, 'content' => $content];
            }
            if ($translations === []) {
                throw ValidationException::withMessages(['translations' => __('validation.required', ['attribute' => 'translations'])]);
            }
            $attributes['translations'] = $translations;
        } else {
            $attributes['title'] = $validated['title'];
            $attributes['content'] = $validated['content'] ?? '';
        }

        if (array_key_exists('topics', $validated)) {
            $attributes['topics'] = $validated['topics'];
        }

        if (array_key_exists('eyecatch', $validated)) {
            $attributes['eyecatch'] = $validated['eyecatch'];
        }

        if (isset($validated['slug'])) {
            $attributes['slug'] = $validated['slug'];
        }

        return $attributes;
    }

    private function publicationTimeUtc(string $input, ?CarbonImmutable $existing): CarbonImmutable
    {
        $zone = new DateTimeZone(config('app.business_timezone'));

        // An unchanged minute retains the saved seconds and the exact occurrence of a repeated hour.
        if ($existing !== null && $existing->setTimezone($zone)->format('Y-m-d\TH:i') === $input) {
            return $existing->utc();
        }

        // Parse the clock reading without allowing PHP to normalize a local DST gap.
        $clock = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $input, 'UTC');
        $timestamp = $clock->getTimestamp();
        $transitions = $zone->getTransitions($timestamp - 86400, $timestamp + 86400);
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$zone->getOffset($clock)];

        // Only offsets in effect at their candidate UTC instant are valid.
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $clock->subSeconds($offset);
            if ($zone->getOffset($candidate) === $offset) {
                $matches[] = $candidate;
            }
        }

        if (count($matches) !== 1) {
            throw ValidationException::withMessages([
                'published_at' => $matches === []
                    ? __('This local time does not exist. Choose another publication time.')
                    : __('This local time occurs twice. Choose another publication time.'),
            ]);
        }

        return $matches[0];
    }
}
