<?php
namespace Peyvast\Auth\Infrastructure\Providers;

defined( 'ABSPATH' ) || exit;

interface BalanceProviderInterface {
	public function balance(): ProviderResult;
}
