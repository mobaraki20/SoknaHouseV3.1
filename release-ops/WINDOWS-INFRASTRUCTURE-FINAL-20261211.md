# Windows infrastructure final delivery — 2026-12-11

Owner goal: independent official Windows packages, no Library dependency, universal installs, minimal UX, no unnecessary rebuilds.

Prerequisites 1.0.23: field accepted by owner on cafe, Public LAN and second device access. 1.0.24 work: safe open-helper guard, downgrade refusal, precise valid Web link status. Full repair/recovery of linked Web still gated until independently qualified. Branch fix/prerequisites-public-lan-20261211; prior build run 48791255946 and native run 48793064904.

Maintenance 0.3.31 R2: accepted exact two-origin run 48763695733, artifact 16511682848; both 0.3.29 and 0.3.30. Official R1 is published, R2 publish run 48763736462 failed HTTP 403. Do not repeat accepted tests or override permission restrictions.

Windows Services 1.1.30 candidate: base 1.1.29 artifact 15833534725/run 47321358113 (old repo), exact Runtime 1.0.7/Print 6.2.11 retained, exact 0331 pair artifact 16510872604/run 48760477434, Recovery 0.1.7 built from current source, not approved for replacing existing Recovery. Existing core and first-provision guards retained; new installer refuses open setup UI or host. Native component activation, clean, upgrade, same version, downgrade, cancellation/retry, locked component rollback, recovery after Windows reinstall, offline dependencies, pairing, data/identity retention remain acceptance gates as applicable. Never mark build-only as production.

PHP 8.3+ target; current exact lock 8.2.34. Prior vendor input verification operation was blocked, not a technical failure. Do not repeat a denied operation or replace pinned vendor bytes without qualification. GitHub release permission 403 is an independent delivery blocker. Preserve exact checksums and test receipts. No new release factory, no deployment to operational cafe.
