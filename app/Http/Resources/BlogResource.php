<?php

namespace App\Http\Resources;

use App\Models\Blog;
use App\Services\TextTranslationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Blog
 */
class BlogResource extends JsonResource
{
    /**
     * Whether to ship the full article body.
     *
     * Off by default: the listing screens send dozens of rows at once, and
     * inlining every post's HTML there would dwarf the rest of the page. The
     * screens that actually render an article call withContent().
     */
    private bool $withContent = false;

    /**
     * The text as it was written, and where its translations stand, for the
     * admin screens — which must never load a translation into the form that
     * saves the original. Everyone else gets the visitor's language.
     */
    private bool $forAdmin = false;

    public function forAdmin(): static
    {
        $this->forAdmin = true;

        return $this;
    }

    public function withContent(): static
    {
        $this->withContent = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->wording('title'),
            'slug' => $this->slug,
            'excerpt' => $this->wording('excerpt'),

            // Sanitised on write by HtmlSanitizer, so the pages that render it
            // with dangerouslySetInnerHTML are rendering an allowlisted subset.
            $this->mergeWhen($this->withContent, fn () => [
                'content' => $this->wording('content'),
            ]),

            'status' => $this->status,
            'is_published' => $this->isPublished(),
            'published_at' => $this->published_at?->toIso8601String(),
            'cover_url' => $this->coverUrl(),
            'reading_minutes' => $this->readingMinutes(),
            'author' => $this->whenLoaded(
                'author',
                fn () => $this->author === null ? null : [
                    'id' => $this->author->id,
                    'name' => trim("{$this->author->first_name} {$this->author->last_name}"),
                ],
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            $this->mergeWhen($this->forAdmin, fn () => [
                'is_translating' => $this->is_translating,
                'is_translated' => app(TextTranslationService::class)->isCurrent($this->resource),
            ]),
        ];
    }

    private function wording(string $field): ?string
    {
        return $this->forAdmin ? $this->resource->{$field} : $this->textFor($field);
    }
}
