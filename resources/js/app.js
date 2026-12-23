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

window.Alpine = Alpine;
Alpine.start();
