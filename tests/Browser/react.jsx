import {StrictMode, useMemo, useState} from 'react';
import {createRoot} from 'react-dom/client';
import {loadStripe} from '@stripe/stripe-js';
import {AddressElement, CardElement, Elements, EmbeddedCheckout, EmbeddedCheckoutProvider, PaymentElement, useElements, useStripe} from '@stripe/react-stripe-js';
import {CheckoutElementsProvider, PaymentElement as CheckoutPaymentElement, useCheckoutElements} from '@stripe/react-stripe-js/checkout';

const {kind, secret} = Object.fromEntries(new URLSearchParams(location.search));
const stripePromise = loadStripe('pk_test_shop');

const Payment = () => {
    const stripe = useStripe();
    const elements = useElements();
    const [message, setMessage] = useState('');
    const [isComplete, setComplete] = useState(false);
    const pay = async (event) => {
        event.preventDefault();
        const {error, paymentIntent} = await stripe.confirmPayment({elements, confirmParams: {return_url: `${location.origin}/thanks`}, redirect: 'if_required'});
        setMessage(error ? error.message : paymentIntent.status);
    };

    return (
        <form onSubmit={pay}>
            <PaymentElement options={{layout: 'tabs'}} onChange={(event) => setComplete(event.complete)} />
            <AddressElement options={{mode: 'shipping', allowedCountries: ['GB', 'US']}} />
            <button disabled={!stripe || !isComplete}>Pay</button>
            <output>{message}</output>
        </form>
    );
};

const Card = () => {
    const stripe = useStripe();
    const elements = useElements();
    const [message, setMessage] = useState('');
    const pay = async () => {
        const {error, paymentIntent} = await stripe.confirmCardPayment(secret, {payment_method: {card: elements.getElement(CardElement), billing_details: {name: 'Ada'}}});
        setMessage(error ? error.message : paymentIntent.status);
    };

    return <><CardElement options={{style: {base: {fontSize: '18px'}}}} /><button onClick={pay} disabled={!stripe}>Pay</button><output>{message}</output></>;
};

const Order = () => {
    const state = useCheckoutElements();
    const [message, setMessage] = useState('');
    if (state.type !== 'success') {
        return <output>{state.type === 'error' ? state.error.message : 'Loading'}</output>;
    }
    const {checkout} = state;
    const say = async (action) => {
        const result = await action;
        setMessage(result.type === 'error' ? result.error.message : 'fine');
    };

    return (
        <>
            <h1>{checkout.lineItems[0].name}: {checkout.total.total.amount}</h1>
            <button onClick={() => say(checkout.applyPromotionCode('NOPE'))}>Wrong code</button>
            <button onClick={() => say(checkout.applyPromotionCode('SPRING'))}>Right code</button>
            <button onClick={() => say(checkout.updateEmail('ada@example.com'))}>Email</button>
            <CheckoutPaymentElement />
            <button onClick={() => say(checkout.confirm())} disabled={!checkout.canConfirm}>Pay</button>
            <output>{message}</output>
        </>
    );
};

const Embedded = () => {
    const [isDone, setDone] = useState(false);
    const options = useMemo(() => ({clientSecret: secret, onComplete: () => setDone(true)}), []);

    return <><EmbeddedCheckoutProvider stripe={stripePromise} options={options}><EmbeddedCheckout /></EmbeddedCheckoutProvider><output>{isDone ? 'done' : ''}</output></>;
};

const pages = {
    payment: () => <Elements stripe={stripePromise} options={{clientSecret: secret, appearance: {theme: 'stripe', variables: {colorPrimary: '#5b21b6'}, rules: {'.Label': {textTransform: 'uppercase'}}}}}><Payment /></Elements>,
    card: () => <Elements stripe={stripePromise}><Card /></Elements>,
    checkout: () => <CheckoutElementsProvider stripe={stripePromise} options={{clientSecret: secret}}><Order /></CheckoutElementsProvider>,
    embedded: Embedded,
};
const Page = pages[kind];
createRoot(document.querySelector('main')).render(<StrictMode><Page /></StrictMode>);
