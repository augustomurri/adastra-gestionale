<?php

namespace App\Form;

use App\Entity\Company;
use App\Enum\PaymentMethod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type as T;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CompanyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $b, array $options): void
    {
        $b
            ->add('name', T\TextType::class, ['empty_data' => '', 'label' => 'Ragione sociale'])
            ->add('vatNumber', T\TextType::class, ['empty_data' => '', 'label' => 'Partita IVA'])
            ->add('taxCode', T\TextType::class, ['empty_data' => '', 'label' => 'Codice fiscale'])
            ->add('taxRegime', T\ChoiceType::class, ['label' => 'Regime fiscale', 'choices' => [
                'RF01 – Ordinario' => 'RF01',
                'RF02 – Contribuenti minimi' => 'RF02',
                'RF19 – Forfettario' => 'RF19',
                'RF18 – Altro' => 'RF18',
            ]])
            ->add('address', T\TextType::class, ['empty_data' => '', 'label' => 'Sede legale, indirizzo'])
            ->add('postalCode', T\TextType::class, ['empty_data' => '', 'label' => 'CAP'])
            ->add('city', T\TextType::class, ['empty_data' => '', 'label' => 'Comune'])
            ->add('province', T\TextType::class, ['empty_data' => '', 'label' => 'Prov.', 'attr' => ['maxlength' => 2]])
            ->add('operationalAddress', T\TextType::class, ['label' => 'Sede operativa', 'required' => false])
            ->add('reaOffice', T\TextType::class, ['label' => 'REA, provincia', 'required' => false, 'attr' => ['maxlength' => 2]])
            ->add('reaNumber', T\TextType::class, ['label' => 'REA, numero', 'required' => false])
            ->add('shareCapital', T\NumberType::class, ['label' => 'Capitale sociale (€)', 'required' => false, 'scale' => 2, 'input' => 'string'])
            ->add('singleShareholder', T\CheckboxType::class, ['label' => 'Società a socio unico', 'required' => false])
            ->add('email', T\EmailType::class, ['label' => 'Email', 'required' => false])
            ->add('pec', T\EmailType::class, ['label' => 'PEC', 'required' => false])
            ->add('phone', T\TextType::class, ['label' => 'Telefono', 'required' => false])
            ->add('website', T\TextType::class, ['label' => 'Sito web', 'required' => false])
            ->add('iban', T\TextType::class, ['label' => 'IBAN', 'required' => false])
            ->add('bankName', T\TextType::class, ['label' => 'Banca', 'required' => false])
            ->add('defaultVatRate', T\NumberType::class, ['empty_data' => '0', 'label' => 'Aliquota IVA predefinita (%)', 'scale' => 2, 'input' => 'string'])
            ->add('defaultPaymentMethod', T\EnumType::class, ['class' => PaymentMethod::class, 'label' => 'Modalità di pagamento predefinita', 'choice_label' => fn (PaymentMethod $m) => $m->label()])
            ->add('defaultPaymentDays', T\IntegerType::class, ['label' => 'Pagamento a giorni', 'empty_data' => '30'])
            ->add('quoteValidityDays', T\IntegerType::class, ['label' => 'Validità dei preventivi (giorni)', 'empty_data' => '30'])
            ->add('quoteTerms', T\TextareaType::class, ['label' => 'Condizioni predefinite dei preventivi', 'required' => false, 'attr' => ['rows' => 6]])
            ->add('invoiceNotes', T\TextareaType::class, ['label' => 'Note predefinite delle fatture', 'required' => false, 'attr' => ['rows' => 3]])
            ->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
                $c = $event->getData();
                foreach (['vatNumber', 'taxCode', 'province', 'reaOffice', 'iban'] as $f) {
                    $v = strtoupper(preg_replace('/\s+/', '', (string) $c->$f));
                    $c->$f = $v === '' && in_array($f, ['reaOffice', 'iban'], true) ? null : $v;
                }
            });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Company::class]);
    }
}
