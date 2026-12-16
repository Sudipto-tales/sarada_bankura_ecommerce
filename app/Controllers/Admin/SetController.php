<?php

namespace App\Controllers\Admin;

use App\Services\Catalog\SetException;
use App\Services\Catalog\SetService as Sets;
use App\Services\Media\MediaException;
use App\Services\Media\MediaService as Media;
use Vayu\Database\DB;
use Vayu\Http\Request;
use Vayu\Http\Response;

/** Catalog → Scenario sets (docs/scenario-sets.md). Writes go through SetService. */
class SetController
{
    /** Upload input → media role. One file per input (the Request parses single files only). */
    public const IMAGES = [
        'img_cover' => ['cover', 'Full scene', 'The whole picture, all parts side by side'],
        'img_wall' => ['gallery', 'Full scene on a wall', 'Room photo of the finished scene'],
        'img_scenario' => ['scenario', 'Small square', 'Square crop of the full scene for part pages'],
        'img_banner' => ['banner', 'Banner (3 : 1)', 'Wide strip for the "How this set works" card'],
    ];

    public function index(): Response
    {
        $sets = DB::select('SELECT s.*, ' . Media::coverSql('set', 's.id') . ' AS cover FROM product_sets s ORDER BY s.name');
        $rows = [];
        $count = ['all' => 0, 'active' => 0, 'draft' => 0, 'archived' => 0, 'blocked' => 0];
        foreach ($sets as $s) {
            $parts = Sets::parts((int) $s['id']);
            $total = array_sum(array_map(static fn($p) => (float) $p['price'], $parts));
            $out = [];
            foreach ($parts as $i => $p) {
                if (!$p['buyable']) {
                    $out[] = 'Part ' . ($i + 1) . ' out';
                }
            }
            $shown = Sets::shownPart($s['shown_product_id'], array_map(static fn($p) => (int) $p['product_id'], $parts));
            $rows[] = $s + ['shown' => $shown, 'parts' => $parts, 'total' => $total, 'out' => $out];
            $count['all']++;
            $count[$s['status']] = ($count[$s['status']] ?? 0) + 1;
            if ($out && $s['status'] === 'active') {
                $count['blocked']++;
            }
        }

        return view('admin.catalog.sets', [
            'active' => 'sets', 'rows' => $rows, 'count' => $count,
            'success' => session()->get('success'), 'error' => session()->get('error'),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, ['status' => 'draft'], [], []);
    }

    public function edit(string $id): Response
    {
        $set = Sets::find((int) $id);
        if (!$set) {
            return redirect(route('admin.sets.index'));
        }
        $images = [];
        foreach (Media::linksFor('set', (int) $id) as $l) {
            $images[$l['role']] ??= $l;
        }

        return $this->form((int) $id, $set, Sets::parts((int) $id), $images);
    }

    public function store(Request $request): Response
    {
        return $this->save($request, null);
    }

    public function update(Request $request, string $id): Response
    {
        return $this->save($request, (int) $id);
    }

    public function destroy(string $id): Response
    {
        $set = Sets::find((int) $id);
        if ($set) {
            Sets::delete((int) $id);
            session()->flash('success', 'Set "' . $set['name'] . '" deleted. Its parts stay as ordinary products.');
        }

        return redirect(route('admin.sets.index'));
    }

    private function save(Request $request, ?int $id): Response
    {
        $ids = (array) $request->input('part_id', []);
        $labels = (array) $request->input('part_label', []);
        $positions = (array) $request->input('part_position', []);
        $parts = [];
        foreach (array_values($ids) as $i => $pid) {
            $parts[] = ['product_id' => (int) $pid, 'part_label' => $labels[$i] ?? null, 'position' => $positions[$i] ?? null];
        }
        $data = [];
        foreach (['name', 'slug', 'status', 'description', 'set_price', 'shown_product_id', 'meta_title', 'meta_description'] as $k) {
            $data[$k] = $request->input($k);
        }
        try {
            $setId = Sets::save($id, $data, $parts);
        } catch (SetException $e) {
            session()->flash('error', $e->getMessage());
            session()->flash('old', ['data' => $data, 'parts' => $parts]);

            return redirect($id === null ? route('admin.sets.create') : route('admin.sets.edit', ['id' => $id]));
        }
        $this->storeImages($request, $setId);
        session()->flash('success', 'Set "' . trim((string) $data['name']) . '" saved.');

        return redirect(route('admin.sets.edit', ['id' => $setId]));
    }

    private function storeImages(Request $request, int $setId): void
    {
        foreach (self::IMAGES as $input => [$role]) {
            $file = $request->file($input);
            if (!$file || $file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            try {
                $m = Media::storeUpload($file, ['kinds' => ['image']]);
                Media::replaceRole('set', $setId, (int) $m['id'], $role);
            } catch (MediaException $e) {
                session()->flash('error', self::IMAGES[$input][1] . ': ' . $e->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $set @param list<array<string,mixed>> $parts @param array<string,array<string,mixed>> $images */
    private function form(?int $id, array $set, array $parts, array $images): Response
    {
        $old = session()->get('old');
        if (is_array($old)) {
            $set = array_merge($set, array_filter($old['data'], static fn($v) => $v !== null));
            $byId = [];
            foreach ($parts as $p) {
                $byId[(int) $p['product_id']] = $p;
            }
            $parts = [];
            foreach ($old['parts'] as $p) {
                $live = $byId[(int) $p['product_id']] ?? DB::selectOne('SELECT p.id AS product_id, p.name, p.sku, pr.price FROM products p LEFT JOIN product_pricing pr ON pr.product_id = p.id WHERE p.id = ?', [(int) $p['product_id']]);
                if ($live) {
                    $parts[] = array_merge($live, ['part_label' => $p['part_label'], 'position' => $p['position']]);
                }
            }
        }

        return view('admin.catalog.set-form', [
            'active' => 'sets', 'id' => $id, 'set' => $set, 'parts' => $parts, 'images' => $images,
            'success' => session()->get('success'), 'error' => session()->get('error'),
        ]);
    }
}
