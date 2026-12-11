# ERP main release verification — 11 December 2026

Owner authorization covers merging ERP accounting into main and deploying ERP only. Website and automatic financial enrollment are excluded.

GitHub Actions run 105: frontend checks and dependency audits passed; Laravel had 622 passing and 70 failing tests. The failures originated in the disposable database identity guard because the randomly mapped host port differed from MySQL's internal 3306. The workflow now binds 3306 consistently on its isolated runner, retaining all database/environment/loopback/transaction guards. Main triggers are included.

The authenticated encrypted ERP database/config/private-file/public-file backup was verified. An independent socket-only MariaDB 10.11.20 restored all 98 original tables with exact row hashes. Target-engine migration rehearsal rejected generated CHAR claim keys whose values depended on PAD_CHAR_TO_FULL_LENGTH. Recognition and asset lifecycle claim hashes now explicitly RTRIM the source, preserving active uniqueness and nullable release semantics. No live migrations were run when this was detected.

Publication is gated on revised CI and complete MariaDB rehearsal, original-row/column preservation, fresh backup and HTTPS smoke checks. No reset, seed or historical adoption belongs to this rollout. Accounting activation gates remain subject to reviewed entity/policy/cutover prerequisites. Preserve old releases and additive schema for code rollback; never drop populated financial history or restore older backups over newer activity.
