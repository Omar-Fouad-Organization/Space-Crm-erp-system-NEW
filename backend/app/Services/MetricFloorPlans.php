<?php

namespace App\Services;

use Brick\Math\{BigDecimal, RoundingMode};
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

/** Measured layouts use integer centimetres; legacy drawing units are never reinterpreted. */
class MetricFloorPlans
{
    private ?int $physicalEdit = null;

    public function metric(?object $plan): bool
    {
        return $plan?->hall_width_cm !== null && $plan?->hall_depth_cm !== null;
    }

    private function scope(int $exhibition, string $hall, object $actor, bool $write = false): void
    {
        $crm = app(CrmService::class);
        $write ? $crm->operation('booths', 'layout.edit', $actor) : $crm->authorize('booths', $actor);
        abort_unless(app(RecordAccess::class)->query('exhibitions', $actor)->where('id', $exhibition)->exists(), 404);
        abort_if(mb_strlen($hall) > 100, 422);
    }

    private function booths(int $exhibition, string $hall, object $actor)
    {
        return app(RecordAccess::class)->query('booths', $actor)->where('exhibition_id', $exhibition)
            ->whereRaw("CAST(COALESCE(hall,'') AS BINARY) = CAST(? AS BINARY)", [$hall]);
    }

    private function metreRule(): array
    {
        return ['required', 'numeric', 'min:0.01', 'max:9999.99', 'regex:/^\d{1,4}(?:\.\d{1,2})?$/'];
    }

    public function centimetres(mixed $metres): int
    {
        return BigDecimal::of((string) $metres)->multipliedBy(100)->toInt();
    }

    public function metres(int $cm): string
    {
        return (string) BigDecimal::of($cm)->dividedBy(100, 2);
    }

    public function halls(int $exhibition, object $actor): array
    {
        $this->scope($exhibition, '', $actor);
        // PHP strict keys preserve case, trailing spaces and UTF-8 independently of SQL collation.
        $halls = [];
        foreach (app(RecordAccess::class)->query('booths', $actor)->where('exhibition_id', $exhibition)->pluck('hall')
            ->merge(DB::table('floor_plans')->where('exhibition_id', $exhibition)->pluck('hall')) as $hall) {
            $value = (string) ($hall ?? '');
            if (!in_array($value, $halls, true)) $halls[] = $value;
        }
        sort($halls, SORT_STRING);
        return ['data' => $halls];
    }

    public function legacyReference(?object $plan, int $exhibition, string $hall, object $actor): ?array
    {
        $snapshot = $this->metric($plan) ? json_decode($plan->legacy_snapshot ?? 'null', true) : $this->legacySnapshot($plan, $exhibition, $hall, $actor);
        if (!$snapshot || (empty($snapshot['placements']) && empty($snapshot['keepouts']) && empty($snapshot['background_path']))) return null;
        $snapshot['background_url'] = !empty($snapshot['background_path']) && $plan
            ? 'workspace/floorplan/plan/'.$plan->id.'/legacy-background?revision='.$plan->revision : null;
        unset($snapshot['background_path'], $snapshot['background_mime']);
        return $snapshot;
    }

    private function legacySnapshot(?object $plan, int $exhibition, string $hall, object $actor, bool $lock = false, $lockedBooths = null): array
    {
        $booths = $lockedBooths ?? $this->booths($exhibition, $hall, $actor)->get()->keyBy('id');
        $placements = [];
        $legacy = DB::table('booth_layouts')->whereNull('archived_floor_plan_id')->whereIn('booth_id', $booths->keys());
        if ($lock) $legacy->lockForUpdate();
        foreach ($legacy->get() as $row) {
            $booth = $booths[$row->booth_id];
            $placements[] = ['booth_id' => $row->booth_id, 'x' => $row->x, 'y' => $row->y, 'width' => $row->width, 'height' => $row->height,
                'name' => $booth->name, 'size_sqm' => $booth->size_sqm, 'footprint_width_m' => $booth->footprint_width_m, 'footprint_depth_m' => $booth->footprint_depth_m];
        }
        return ['width' => $plan?->width ?? 1000, 'height' => $plan?->height ?? 600,
            'placements' => $placements, 'keepouts' => json_decode($plan?->keepouts ?? '[]', true),
            'background_path' => $plan?->background_path, 'background_mime' => $plan?->background_mime];
    }

    /** Booth -> exhibition -> plan matches CRM physical edits; recheck inventory after every lock acquisition. */
    private function locked(int $exhibition, string $hall, int $version, object $actor): array
    {
        $rows = $this->booths($exhibition, $hall, $actor)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $ids = $rows->keys()->all();
        foreach ($rows as $row) abort_unless((int) $row->exhibition_id === $exhibition && (string) ($row->hall ?? '') === $hall, 409, 'Booth scope changed; reload the measured plan.');
        DB::table('exhibitions')->where('id', $exhibition)->lockForUpdate()->first();
        $this->scope($exhibition, $hall, $actor, true);
        abort_unless($this->booths($exhibition, $hall, $actor)->orderBy('id')->pluck('id')->all() === $ids, 409, 'Hall inventory changed; reload the measured plan.');
        $plan = DB::table('floor_plans')->where('exhibition_id', $exhibition)->where('hall', $hall)->lockForUpdate()->first();
        abort_unless((int) ($plan?->revision ?? 0) === $version, 409, 'This hall plan changed; reload before saving.');
        if (!$plan) {
            $id = DB::table('floor_plans')->insertGetId(['exhibition_id' => $exhibition, 'hall' => $hall, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $plan = DB::table('floor_plans')->find($id);
        }
        return [$plan, $rows];
    }

    public function configure(array $input, object $actor): array
    {
        abort_if(array_diff(array_keys($input), ['exhibition_id', 'hall', 'expected_version', 'width_m', 'depth_m', 'confirm_legacy_archive']), 422, 'Unsupported hall fields.');
        $v = Validator::make($input, ['exhibition_id' => 'required|integer', 'hall' => 'present|nullable|string|max:100', 'expected_version' => 'required|integer|min:0',
            'width_m' => $this->metreRule(), 'depth_m' => $this->metreRule(), 'confirm_legacy_archive' => 'sometimes|accepted'])->validate();
        $hall = $v['hall'] ?? ''; $this->scope($v['exhibition_id'], $hall, $actor, true);
        return DB::transaction(function () use ($v, $hall, $actor) {
            [$plan, $booths] = $this->locked($v['exhibition_id'], $hall, $v['expected_version'], $actor);
            $width = $this->centimetres($v['width_m']); $height = $this->centimetres($v['depth_m']);
            $changes = ['hall_width_cm' => $width, 'hall_depth_cm' => $height, 'revision' => $plan->revision + 1, 'updated_at' => now()];
            if (!$this->metric($plan)) {
                $snapshot = $this->legacySnapshot($plan, $v['exhibition_id'], $hall, $actor, true, $booths);
                abort_if(($snapshot['placements'] || $snapshot['keepouts']) && empty($v['confirm_legacy_archive']), 422,
                    'Confirm archiving the existing drawing as a read-only reference. Its coordinates will not be converted to metres.');
                $changes['legacy_snapshot'] = json_encode($snapshot, JSON_THROW_ON_ERROR);
                $changes['metric_keepouts'] = '[]';
                // Only the new archive FK changes. Original geometry, author and timestamps remain byte-for-byte.
                DB::table('booth_layouts')->whereNull('archived_floor_plan_id')->whereIn('booth_id', $booths->keys())->update(['archived_floor_plan_id' => $plan->id]);
            } else {
                foreach (DB::table('floor_plan_metric_placements')->where('floor_plan_id', $plan->id)->lockForUpdate()->get() as $row) $this->bounds((array) $row, $width, $height);
                foreach (json_decode($plan->metric_keepouts ?? '[]', true) as $shape) $this->bounds($shape, $width, $height);
            }
            DB::table('floor_plans')->where('id', $plan->id)->update($changes);
            app(CrmService::class)->audit('floor_plans', $plan->id, 'configure_measured_hall', $actor->id,
                ['revision' => $plan->revision, 'hall_width_cm' => $plan->hall_width_cm, 'hall_depth_cm' => $plan->hall_depth_cm],
                ['revision' => $plan->revision + 1, 'hall_width_cm' => $width, 'hall_depth_cm' => $height, 'legacy_archived' => !$this->metric($plan)]);
            return app(FloorPlans::class)->read($v['exhibition_id'], $hall, $actor);
        }, 3);
    }

    public function rows(object $plan, object $actor): array
    {
        $booths = $this->booths($plan->exhibition_id, $plan->hall, $actor)->get()->keyBy('id');
        return DB::table('floor_plan_metric_placements')->where('floor_plan_id', $plan->id)->whereIn('booth_id', $booths->keys())->orderBy('booth_id')->get()
            ->map(function ($p) use ($booths) { $b = $booths[$p->booth_id]; return ['booth_id' => $p->booth_id, 'x' => $p->x, 'y' => $p->y, 'width' => $p->width, 'height' => $p->height,
                'orientation' => $p->orientation, 'footprint_width_m' => $b->footprint_width_m, 'footprint_depth_m' => $b->footprint_depth_m, 'size_sqm' => $b->size_sqm]; })->all();
    }

    private function bounds(array $shape, int $width, int $height): void
    {
        abort_if($shape['x'] + $shape['width'] > $width || $shape['y'] + $shape['height'] > $height, 422, 'The physical booth or protected area must fit inside the measured hall.');
    }

    private function overlaps(array $a, array $b): bool
    {
        return $a['x'] < $b['x'] + $b['width'] && $a['x'] + $a['width'] > $b['x'] && $a['y'] < $b['y'] + $b['height'] && $a['y'] + $a['height'] > $b['y'];
    }

    public function guardPhysicalEdit(?object $before, array $data): void
    {
        if (!$before || $this->physicalEdit === (int) $before->id) return;
        foreach (['size_sqm', 'footprint_width_m', 'footprint_depth_m'] as $field) {
            $next = array_key_exists($field, $data) ? $data[$field] : $before->$field;
            if (($next === null ? null : (string) BigDecimal::of((string) $next)->toScale(2)) !== ($before->$field === null ? null : (string) BigDecimal::of((string) $before->$field)->toScale(2))
                && DB::table('floor_plan_metric_placements')->where('booth_id', $before->id)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages([$field => 'Edit this placed booth through its measured hall plan, or unplace it before changing its physical dimensions.']);
            }
        }
    }

    /** Called inside the ordinary CRM transaction with booth/exhibition locks still held. */
    public function physicalInventoryChanged(?object $before, object $after, object $actor): void
    {
        if (!$before || $this->physicalEdit === (int) $after->id) return;
        $changed = false;
        foreach (['size_sqm', 'footprint_width_m', 'footprint_depth_m'] as $field) {
            $changed = $changed || ($before->$field === null ? null : (string) BigDecimal::of((string) $before->$field)->toScale(2))
                !== ($after->$field === null ? null : (string) BigDecimal::of((string) $after->$field)->toScale(2));
        }
        if (!$changed) return;
        $plan = DB::table('floor_plans')->where('exhibition_id', $after->exhibition_id)->where('hall', (string) ($after->hall ?? ''))
            ->whereNotNull('hall_width_cm')->whereNotNull('hall_depth_cm')->lockForUpdate()->first();
        if (!$plan) return;
        DB::table('floor_plans')->where('id', $plan->id)->update(['revision' => $plan->revision + 1, 'updated_at' => now()]);
        app(CrmService::class)->audit('floor_plans', $plan->id, 'physical_inventory_change', $actor->id,
            ['revision' => $plan->revision], ['revision' => $plan->revision + 1, 'booth_id' => $after->id]);
    }

    private function resize(object $booth, array $placement, object $actor): object
    {
        if (!array_key_exists('footprint_width_m', $placement) && !array_key_exists('footprint_depth_m', $placement)) return $booth;
        if ($booth->footprint_width_m !== null && $booth->footprint_depth_m !== null
            && BigDecimal::of((string) $placement['footprint_width_m'])->isEqualTo($booth->footprint_width_m)
            && BigDecimal::of((string) $placement['footprint_depth_m'])->isEqualTo($booth->footprint_depth_m)) return $booth;
        $payload = [];
        foreach (array_keys(config('crm.resources.booths.fields')) as $field) $payload[$field] = $booth->$field ?? null;
        $payload['footprint_width_m'] = $placement['footprint_width_m']; $payload['footprint_depth_m'] = $placement['footprint_depth_m'];
        $payload['size_sqm'] = (string) BigDecimal::of((string) $payload['footprint_width_m'])->multipliedBy((string) $payload['footprint_depth_m'])->toScale(2, RoundingMode::HALF_UP);
        $previous = $this->physicalEdit; $this->physicalEdit = (int) $booth->id;
        try { app(CrmService::class)->save('booths', $payload, $actor, $booth->id); }
        finally { $this->physicalEdit = $previous; }
        return DB::table('booths')->find($booth->id);
    }

    public function save(array $input, object $actor): array
    {
        abort_if(array_diff(array_keys($input), ['exhibition_id', 'hall', 'expected_version', 'unit', 'placements', 'keepouts']), 422, 'Unsupported measured layout fields.');
        $v = Validator::make($input, ['exhibition_id' => 'required|integer', 'hall' => 'present|nullable|string|max:100', 'expected_version' => 'required|integer|min:0', 'unit' => 'required|in:cm',
            'placements' => 'present|array|max:2000', 'placements.*' => 'array:booth_id,x,y,orientation,footprint_width_m,footprint_depth_m', 'placements.*.booth_id' => 'required|integer|distinct',
            'placements.*.x' => 'required|integer|min:0|max:999999', 'placements.*.y' => 'required|integer|min:0|max:999999', 'placements.*.orientation' => 'required|integer|in:0,90',
            'placements.*.footprint_width_m' => ['sometimes', 'required_with:placements.*.footprint_depth_m', ...array_slice($this->metreRule(), 1)],
            'placements.*.footprint_depth_m' => ['sometimes', 'required_with:placements.*.footprint_width_m', ...array_slice($this->metreRule(), 1)],
            'keepouts' => 'sometimes|array|max:100', 'keepouts.*' => 'array:x,y,width,height,label', 'keepouts.*.label' => 'required|string|max:100',
            'keepouts.*.x' => 'required|integer|min:0|max:999999', 'keepouts.*.y' => 'required|integer|min:0|max:999999',
            'keepouts.*.width' => 'required|integer|min:1|max:999999', 'keepouts.*.height' => 'required|integer|min:1|max:999999'])->validate();
        $hall = $v['hall'] ?? ''; $this->scope($v['exhibition_id'], $hall, $actor, true);
        return DB::transaction(function () use ($v, $hall, $actor) {
            [$plan, $booths] = $this->locked($v['exhibition_id'], $hall, $v['expected_version'], $actor);
            abort_unless($this->metric($plan), 409, 'Configure the actual hall width and depth before placing physical booths.');
            $before = DB::table('floor_plan_metric_placements')->where('floor_plan_id', $plan->id)->lockForUpdate()->get()->keyBy('booth_id');
            $keepouts = $v['keepouts'] ?? json_decode($plan->metric_keepouts ?? '[]', true);
            foreach ($keepouts as $shape) $this->bounds($shape, $plan->hall_width_cm, $plan->hall_depth_cm);
            $placements = [];
            foreach ($v['placements'] as $p) {
                abort_unless(isset($booths[$p['booth_id']]), 404);
                abort_if(array_key_exists('footprint_width_m', $p) !== array_key_exists('footprint_depth_m', $p), 422, 'Provide both physical booth dimensions.');
                $booth = $this->resize($booths[$p['booth_id']], $p, $actor);
                abort_if($booth->footprint_width_m === null || $booth->footprint_depth_m === null, 422, 'Verify both physical booth dimensions before placing it.');
                $w = $this->centimetres($booth->footprint_width_m); $d = $this->centimetres($booth->footprint_depth_m);
                abort_if($w <= 0 || $d <= 0, 422, 'Physical booth dimensions must be positive.');
                $shape = ['booth_id' => (int) $p['booth_id'], 'x' => (int) $p['x'], 'y' => (int) $p['y'], 'width' => $p['orientation'] == 90 ? $d : $w,
                    'height' => $p['orientation'] == 90 ? $w : $d, 'orientation' => (int) $p['orientation']];
                $this->bounds($shape, $plan->hall_width_cm, $plan->hall_depth_cm);
                foreach ($keepouts as $k) abort_if($this->overlaps($shape, $k), 422, 'A booth intersects a protected aisle, door or service area.');
                foreach ($placements as $other) abort_if($this->overlaps($shape, $other), 422, 'Physical booths may not overlap.');
                $placements[] = $shape;
            }
            $ids = array_column($placements, 'booth_id');
            DB::table('floor_plan_metric_placements')->where('floor_plan_id', $plan->id)->whereNotIn('booth_id', $ids)->delete();
            foreach ($placements as $p) {
                $old = $before[$p['booth_id']] ?? null;
                // UNIQUE booth_id prevents a stale scope from creating a second authoritative placement.
                abort_if(DB::table('floor_plan_metric_placements')->where('booth_id', $p['booth_id'])->where('floor_plan_id', '!=', $plan->id)->exists(), 409, 'This booth is placed in a different hall; reload.');
                DB::table('floor_plan_metric_placements')->updateOrInsert(['booth_id' => $p['booth_id']], [...$p, 'floor_plan_id' => $plan->id,
                    'created_by' => $old->created_by ?? $actor->id, 'created_at' => $old->created_at ?? now(), 'updated_at' => now()]);
            }
            DB::table('floor_plans')->where('id', $plan->id)->update(['revision' => $plan->revision + 1, 'metric_keepouts' => json_encode($keepouts, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            app(CrmService::class)->audit('floor_plans', $plan->id, 'measured_layout', $actor->id, ['revision' => $plan->revision, 'placements' => $before->values()],
                ['revision' => $plan->revision + 1, 'unit' => 'cm', 'placements' => $placements, 'keepouts' => $keepouts]);
            return app(FloorPlans::class)->read($v['exhibition_id'], $hall, $actor);
        }, 3);
    }
}
