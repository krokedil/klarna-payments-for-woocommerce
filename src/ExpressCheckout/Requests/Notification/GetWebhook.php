<?php

namespace Krokedil\Klarna\ExpressCheckout\Requests\Notification;

use Krokedil\Klarna\ExpressCheckout\Requests\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Request class for retrieving a notification webhook.
 */
class GetWebhook extends Base {
	/**
	 * Class constructor.
	 *
	 * @param array $arguments Arguments to pass to the request.
	 *
	 * @return void
	 */
	public function __construct( $arguments = array() ) {
		parent::__construct( $arguments );
		$this->method = 'GET';

		$webhook_id      = rawurlencode( $this->arguments['webhook_id'] ?? '' );
		$this->endpoint  = "v2/notification/webhooks/$webhook_id";
		$this->log_title = 'KEC: Get Notification Webhook';
	}
}
