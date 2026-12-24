import Alpine from 'alpinejs';
import purchaseForm from './purchase-form';
import transferForm from './transfer-form';
import inventoryCount from './inventory-count';
import saleCart, { collectForm } from './sale-cart';
import tradeInForm from './trade-in-form';
import creditForm, { creditPaymentForm, creditSignForm, creditTermsForm } from './credit-form';
import supplierReturnForm, { supplierReturnAnswer } from './supplier-return-form';
import { supplierMoneyForm, supplierCorrectionForm } from './supplier-account';

Alpine.data('purchaseForm', purchaseForm);
Alpine.data('transferForm', transferForm);
Alpine.data('inventoryCount', inventoryCount);
Alpine.data('saleCart', saleCart);
Alpine.data('collectForm', collectForm);
Alpine.data('tradeInForm', tradeInForm);
Alpine.data('creditForm', creditForm);
Alpine.data('creditTermsForm', creditTermsForm);
Alpine.data('creditSignForm', creditSignForm);
Alpine.data('creditPaymentForm', creditPaymentForm);
Alpine.data('supplierMoneyForm', supplierMoneyForm);
Alpine.data('supplierCorrectionForm', supplierCorrectionForm);
Alpine.data('supplierReturnForm', supplierReturnForm);
Alpine.data('supplierReturnAnswer', supplierReturnAnswer);

// Envoi d'un formulaire : le bouton montre qu'il travaille. Remis à zéro au retour arrière du navigateur.
document.addEventListener('submit', (event) => {
    if (! event.defaultPrevented && event.target.target !== '_blank') event.submitter?.setAttribute('aria-busy', 'true');
});
window.addEventListener('pageshow', () => document.querySelectorAll('[aria-busy="true"]').forEach((button) => button.removeAttribute('aria-busy')));

window.Alpine = Alpine;
Alpine.start();
