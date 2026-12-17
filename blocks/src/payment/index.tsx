import * as React from "react";

/**
 * Wordpress/WooCommerce dependencies
 */
// @ts-ignore - Can't avoid this issue, but it's loaded in by Webpack
import { decodeEntities } from "@wordpress/html-entities";
// @ts-ignore - Can't avoid this issue, but it's loaded in by Webpack
import { registerPaymentMethod } from "@woocommerce/blocks-registry";
// @ts-ignore - Can't avoid this issue, but it's loaded in by Webpack
import { getSetting } from "@woocommerce/settings";
// @ts-ignore - Can't avoid this issue, but it's loaded in by Webpack
import { applyFilters } from "@wordpress/hooks";
import "./style.scss";

declare global {
  interface Window {
    Klarna?: any;
  }
}

interface Settings {
  title: string;
  description: string;
  iconurl: string;
  orderbuttonlabel: string;
  features: string[];
  inline: boolean;
  sessionurl: string;
  sessionnonce: string;
  placeorderurl: string;
  placeordernonce: string;
  authfailedurl: string;
  authfailednonce: string;
  customertype: string;
}

const settings: Settings = getSetting('klarna_payments_data', {} as Settings);

const title: string = applyFilters('kp_blocks_title', decodeEntities(settings.title || 'Klarna'), settings) as string;
const description: string = applyFilters('kp_blocks_description', decodeEntities(settings.description || ''), settings) as string;
const iconUrl: string = settings.iconurl;
const features: string[] = settings.features;

const CONTAINER_ID = 'klarna_payments_container';

const canMakePayment = (): boolean => {
  return applyFilters('kp_blocks_enabled', true, settings) as boolean;
};

/**
 * POST form data to a WooCommerce AJAX endpoint and return the parsed JSON.
 */
const postForm = async (url: string, data: Record<string, string>): Promise<any> => {
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
    body: new URLSearchParams(data).toString(),
  });

  return response.json();
};

/**
 * Wait for the Klarna Web SDK, which is loaded async, to be ready.
 */
const waitForKlarna = (timeout = 10000): Promise<any> => {
  return new Promise((resolve, reject) => {
    const started = Date.now();
    const check = () => {
      if (window.Klarna && window.Klarna.Payments) {
        resolve(window.Klarna.Payments);
      } else if (Date.now() - started > timeout) {
        reject(new Error('Klarna SDK did not load'));
      } else {
        setTimeout(check, 100);
      }
    };
    check();
  });
};

/**
 * Map the block checkout addresses to the format the Klarna SDK expects.
 */
const toKlarnaAddress = (billing: any, shipping: any) => {
  const billingAddress = {
    given_name: billing.first_name,
    family_name: billing.last_name,
    email: billing.email,
    phone: billing.phone,
    country: billing.country,
    region: billing.state,
    postal_code: billing.postcode,
    city: billing.city,
    street_address: billing.address_1,
    street_address2: billing.address_2,
    organization_name: 'b2b' === settings.customertype ? billing.company : '',
  };

  return {
    billing_address: billingAddress,
    shipping_address: {
      ...billingAddress,
      given_name: shipping.first_name,
      family_name: shipping.last_name,
      country: shipping.country,
      region: shipping.state,
      postal_code: shipping.postcode,
      city: shipping.city,
      street_address: shipping.address_1,
      street_address2: shipping.address_2,
    },
  };
};

/**
 * POC: renders the Klarna widget inline and authorizes in the Klarna popup when the order is placed,
 * the same way the shortcode checkout does, instead of redirecting to the hosted payment page.
 */
const InlineContent: React.FC<any> = (props) => {
  const { billing, shippingData, eventRegistration, emitResponse } = props;
  const { onPaymentSetup, onCheckoutSuccess } = eventRegistration;
  const [status, setStatus] = React.useState<'loading' | 'ready' | 'error'>('loading');
  const [error, setError] = React.useState<string>('');
  const loadCounter = React.useRef(0);

  // Keep the latest addresses for the authorize call, without re-registering the observers on every keystroke.
  const addressRef = React.useRef<any>(null);
  addressRef.current = toKlarnaAddress(billing.billingAddress, shippingData.shippingAddress);

  const loadWidget = React.useCallback(async () => {
    const thisLoad = ++loadCounter.current;
    setStatus('loading');

    try {
      const session = await postForm(settings.sessionurl, { nonce: settings.sessionnonce });
      if (!session.success) {
        throw new Error(String(session.data || 'Could not create a Klarna session'));
      }

      const payments = await waitForKlarna();

      // A newer load has started while we waited, let that one render the widget.
      if (thisLoad !== loadCounter.current) {
        return;
      }

      payments.init({ client_token: session.data.client_token });
      payments.load({ container: '#' + CONTAINER_ID }, addressRef.current, (response: any) => {
        if (thisLoad !== loadCounter.current) {
          return;
        }

        if (response.show_form) {
          setStatus('ready');
        } else {
          setError('Klarna is not available for this purchase.');
          setStatus('error');
        }
      });
    } catch (e: any) {
      if (thisLoad === loadCounter.current) {
        setError(e.message);
        setStatus('error');
      }
    }
  }, []);

  // Reload the widget when anything the Klarna session depends on changes. Debounced, since the block updates the cart in steps.
  const cartTotal = billing.cartTotal?.value;
  const currency = billing.currency?.code;
  const billingCountry = billing.billingAddress?.country;
  const shippingCountry = shippingData.shippingAddress?.country;
  React.useEffect(() => {
    const timer = setTimeout(loadWidget, 500);
    return () => clearTimeout(timer);
  }, [cartTotal, currency, billingCountry, shippingCountry, loadWidget]);

  // Tell the gateway that the block handles the authorization, so it does not create an HPP session.
  React.useEffect(() => {
    return onPaymentSetup(() => ({
      type: emitResponse.responseTypes.SUCCESS,
      meta: { paymentMethodData: { kp_blocks_inline: 'yes' } },
    }));
  }, [onPaymentSetup, emitResponse.responseTypes.SUCCESS]);

  // The order exists now. Open the Klarna popup, then place the order with Klarna using the authorization token.
  React.useEffect(() => {
    return onCheckoutSuccess(async ({ processingResponse }: any) => {
      const details = processingResponse?.paymentDetails || {};
      const orderId = details.order_id;
      const orderKey = details.order_key;
      const failure = (message: string) => ({
        type: emitResponse.responseTypes.ERROR,
        message,
        messageContext: emitResponse.noticeContexts.PAYMENTS,
        retry: true,
      });

      if (!orderId || !orderKey) {
        return failure('Missing order data from the checkout.');
      }

      const payments = await waitForKlarna();

      // Make sure the Klarna session matches the final cart before the customer authorizes.
      await postForm(settings.sessionurl, { nonce: settings.sessionnonce });

      const authorization: any = await new Promise((resolve) => {
        payments.authorize({}, addressRef.current, resolve);
      });

      if (!authorization.authorization_token) {
        postForm(settings.authfailedurl, {
          nonce: settings.authfailednonce,
          order_id: String(orderId),
          order_key: orderKey,
          show_form: authorization.show_form ? 'true' : 'false',
        });

        return failure(
          authorization.show_form
            ? 'The payment with Klarna was cancelled. Please try again.'
            : 'Klarna could not approve the payment. Please choose another payment method.'
        );
      }

      const placed = await postForm(settings.placeorderurl, {
        nonce: settings.placeordernonce,
        order_id: String(orderId),
        order_key: orderKey,
        auth_token: authorization.authorization_token,
      });

      if (!placed.success) {
        return failure('Failed to place the order with Klarna. Please try again.');
      }

      return { type: emitResponse.responseTypes.SUCCESS, redirectUrl: placed.data };
    });
  }, [onCheckoutSuccess, emitResponse]);

  return (
    <div className="kp-block-inline">
      {description && <p>{description}</p>}
      {status === 'loading' && <p className="kp-block-inline__loading">Loading Klarna…</p>}
      {status === 'error' && <p className="kp-block-inline__error">{error}</p>}
      <div id={CONTAINER_ID} />
    </div>
  );
};

const Content: React.FC<any> = (props) => {
  if (settings.inline && props.eventRegistration) {
    return <InlineContent {...props} />;
  }

  return <div>{description}</div>;
};

interface LabelProps {
  components?: {
    PaymentMethodLabel: React.ComponentType<any>;
  };
}

const Label: React.FC<LabelProps> = ({ components }) => {
  const { PaymentMethodLabel } = components;
  const icon = <img src={iconUrl} alt={title} />;

  return <PaymentMethodLabel className="kp-block-label" text={title} icon={icon} />;
};

/**
 * Klarna payments method config.
 */
const KlarnaPaymentsOptions = {
  name: 'klarna_payments',
  label: <Label />,
  content: <Content />,
  edit: <div>{description}</div>,
  placeOrderButtonLabel: settings.orderbuttonlabel,
  canMakePayment: canMakePayment,
  ariaLabel: title,
  supports: {
    features
  }
};

registerPaymentMethod(KlarnaPaymentsOptions);
