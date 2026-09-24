<?php
/**
 * Plugin container — wires the pieces together on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Suppliers\Supplier_Registry;
use ConnectByCode\Suppliers\Supplier_Repository;

defined( 'ABSPATH' ) || exit;

class Plugin {

	private static ?Plugin $instance = null;

	private Supplier_Registry $registry;

	private Supplier_Repository $repository;

	private function __construct() {
		$this->registry   = new Supplier_Registry();
		$this->repository = new Supplier_Repository();
	}

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot(): void {
		Activator::maybe_upgrade();

		( new Admin( $this->registry, $this->repository ) )->register();
		Sync\Scheduler::register();
		Sync\Images::register();
		Update\Updater::register();
	}

	public function registry(): Supplier_Registry {
		return $this->registry;
	}

	public function repository(): Supplier_Repository {
		return $this->repository;
	}
}
