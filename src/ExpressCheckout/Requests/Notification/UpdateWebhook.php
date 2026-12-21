<?php

namespace Krokedil\Klarna\ExpressCheckout\Requests\Notification;

use Krokedil\Klarna\ExpressCheckout\Requests\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Request class for updating a notification webhook. Fields left out stay as they are.
 */
class UpdateWebhook extends Base {
	/**
	 * Class constructor.
	 *
	 * @param array $arguments Arguments to pass to the request.
	 *
	 * @return void
	 */
	public function __construct( $arguments = array() ) {
		parent::__construct( $arguments );
		$this->method = 'PATCH';

		$webhook_id      = rawurlencode( $this->arguments['webhook_id'] ?? '' );
		$this->endpoint  = "v2/notification/webhooks/$webhook_id";
		$this->log_title = 'KEC: Update Notification Webhook';
	}

	/**
	 * Get the request body.
	 *
	 * @return array The request body.
	 */
	public function get_request_body() {
		return $this->arguments['fields'] ?? array();
	}
}
