<?php

namespace OakStack\LaravelReportBuilder\Saved;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use OakStack\LaravelReportBuilder\ReportBuilder;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $source
 * @property array $definition
 * @property bool $is_public
 */
class SavedReport extends Model
{
    protected $guarded = [];

    protected $casts = ['definition' => 'array', 'is_public' => 'boolean'];

    protected $visible = ['name', 'slug', 'source', 'definition', 'is_public', 'created_at'];

    /**
     * The unique index decides who gets the nice slug, not a look into the table beforehand.
     */
    public static function store(array $attributes): self
    {
        $slug = Str::limit(Str::slug($attributes['name']), 100, '') ?: 'report';

        for ($try = 1; ; $try++) {
            try {
                return self::query()->withSavepointIfNeeded(fn () => self::create($attributes + [
                    'slug' => $try === 1 ? $slug : $slug.'-'.Str::lower(Str::random(6)),
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($try === 5) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Own reports and published ones, as long as their source is open to the user.
     *
     * @param  Builder<self>  $query
     */
    public function scopeReadableBy(Builder $query, Authenticatable $user): void
    {
        $query->whereIn('source', array_keys(Definition::sourcesFor($user)))->where(fn (Builder $query) => $query
            ->where('is_public', true)
            ->orWhere('created_by', (string) $user->getAuthIdentifier()));
    }

    /** The report as this reader may see it, whoever saved it. */
    public function open(Authenticatable $reader, array $input = []): ReportBuilder
    {
        return Definition::build($this->source, $this->definition, $reader, $input);
    }
}
