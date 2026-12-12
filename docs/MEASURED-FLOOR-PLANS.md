# Measured halls and booth footprints

The floor-plan workflow starts with a hall's actual width and depth in metres. Each booth uses its verified physical width and depth at that same scale. Background-image pixels never establish physical dimensions.

## Staff workflow

1. Open **Booths → Booth Floor Plan**, select the exhibition, and create/select a hall.
2. Enter **Hall width (m)** and **Hall depth (m)**, then **Save hall**. A hall can exist before any booths. Depth means the length shown vertically on the plan, not ceiling height.
3. Optionally upload a PNG/JPEG cropped to the hall boundary. Replacing artwork does not resize the hall or booths.
4. Use **Create booth** to reuse the existing booth form, prefilled for the selected exhibition/hall. Enter physical dimensions; area is calculated to two decimal places using the existing HALF_UP rule. Existing booths without verified dimensions are never drawn as guessed squares.
5. Select inventory and **Place selected booth**. Enter positions, width and depth in metres and **Apply measurements**, or drag with the grid. Rotation changes orientation, not physical area. Protected areas use the same metre scale.
6. **Save metric plan**, then **Reload saved plan** to verify persistence. Public publication is a separate gated action and remains disabled by default.

Physical resizing requires booth edit permission and the existing commercial checks: reserved/sold or deal-linked booths cannot be silently resized. Saving explicitly confirms size/area changes. The existing recorded price is preserved; any commercial repricing belongs to its existing workflow. Ordinary booth-size edits require unplacing an active metric footprint first.

## Preservation and authority

- Nullable hall dimensions and a separate relational placement table distinguish measured plans from legacy drawings. One centimetre precision avoids floating-point coordinate drift; the interface presents metres.
- Legacy coordinates are never interpreted as metres. First-time configuration explicitly preserves the old drawing as a read-only reference and starts separate measured placements. Original geometry, authors and timestamps remain unchanged; only a new archive reference is populated.
- Existing approved snapshots and their private artwork remain frozen until explicit republication. Draft edits never publish automatically.
- Booth dimensions remain authoritative in `booths.footprint_width_m` / `footprint_depth_m`; geometry is derived server-side, with orientation, bounds, overlap, aisle and revision checks. Resizing uses the normal CRM policy in the same transaction.
- External changes to an unplaced booth's physical dimensions invalidate the corresponding hall revision. Current locking reads prevent stale scope/placement races. Hall reductions cannot crop saved geometry.
- Exact hall identifiers, including case, trailing spaces and Arabic, survive list/configure and normal booth CRUD paths.

## Verification and release

Focused API, real concurrent-process, frontend preservation/geometry and isolated Chrome tests cover hall-first creation, exact sizes, resize confirmation, area rounding, rotation, bounds, aisles, scope changes, legacy retention and unpublished maps. The real dummy-browser flow used a 20 × 30 m hall and changed one 3 × 4 m booth to 6 × 4 m: area became 24 m², price/status stayed unchanged, and financial/publication counts stayed zero. No operational dimensions were guessed or seeded.

Apply migration `2026_12_12_000036_add_measured_floor_plans` schema-first after an authenticated backup and isolated restore rehearsal. Verify original columns/row hashes, then publish the matching application and restart supervised workers. Keep `FLOORPLAN_PUBLICATION_ENABLED=false` and existing accounting posting locks.

Retain all metric placements, archived legacy rows/snapshots, private images and old releases. The migration refuses rollback once measured data exists. Older writers ignore the new archive/metric protections: freeze layout and booth dimension/scope writes during any application rollback, or prefer a compatible roll-forward. Never reset business tables.
