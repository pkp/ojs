<?php

/**
 * @file classes/migration/upgrade/I11107_UpdateNativeImportFilters.inc.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class I11107_UpdateNativeImportFilters
 * @brief The native XML import filters return arrays: declare it in filter_groups, which is not refreshed from filterConfig.xml (as PKP\migration\upgrade\v3_4_0\I7190_UpdateFilters does in 3.4).
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Capsule\Manager as Capsule;

class I11107_UpdateNativeImportFilters extends Migration {
	/**
	 * Run the migrations.
	 * @return void
	 */
	public function up() {
		Capsule::update(
			"UPDATE filter_groups
			SET output_type = CONCAT(output_type, '[]')
			WHERE
				symbolic LIKE 'native-xml=>%'
				AND output_type LIKE 'class::%'
				AND output_type NOT LIKE '%[]'"
		);
	}

	/**
	 * Reverse the migration.
	 * @return void
	 */
	public function down() {
		throw new PKP\install\DowngradeNotSupportedException();
	}
}
