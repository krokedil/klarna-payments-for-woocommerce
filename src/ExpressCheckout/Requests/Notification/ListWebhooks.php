<?php

namespace Krokedil\Klarna\ExpressCheckout\Requests\Notification;

use Krokedil\Klarna\ExpressCheckout\Requests\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Request class for listing the notification webhooks of a Klarna account.
 */
class ListWebhooks extends Base {
	/**
	 * Class constructor.
	 *
	 * @param array $arguments Arguments to pass to the request.
	 *
	 * @return void
	 */
	public function __construct( $arguments = array() ) {
		parent::__construct( $arguments );
		$this->method    = 'GET';
		$this->endpoint  = 'v2/notification/webhooks';
		$this->log_title = 'KEC: List Notification Webhooks';
	}
}
