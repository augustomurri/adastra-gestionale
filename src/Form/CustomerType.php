<?php

namespace App\Form;

use App\Entity\Customer;
use App\Enum\CustomerType as CustomerKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type as T;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CustomerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $b, array $options): void
    {
        $b
            ->add('type', T\EnumType::class, ['class' => CustomerKind::class, 'label' => 'Tipo', 'choice_label' => fn (CustomerKind $t) => $t->label()])
            ->add('name', T\TextType::class, ['empty_data' => '', 'label' => 'Denominazione', 'help' => 'Ragione sociale, oppure cognome e nome per un privato.'])
            ->add('vatNumber', T\TextType::class, ['label' => 'Partita IVA', 'required' => false])
            ->add('taxCode', T\TextType::class, ['label' => 'Codice fiscale', 'required' => false])
            ->add('address', T\TextType::class, ['label' => 'Indirizzo', 'required' => false])
            ->add('postalCode', T\TextType::class, ['label' => 'CAP', 'required' => false])
            ->add('city', T\TextType::class, ['label' => 'Comune', 'required' => false])
            ->add('province', T\TextType::class, ['label' => 'Prov.', 'required' => false, 'attr' => ['maxlength' => 2]])
            ->add('country', T\CountryType::class, ['label' => 'Nazione', 'preferred_choices' => ['IT']])
            ->add('sdiCode', T\TextType::class, ['label' => 'Codice destinatario SDI', 'required' => false, 'attr' => ['maxlength' => 7], 'help' => '7 caratteri; per la PA il codice univoco ufficio di 6. Vuoto se il cliente riceve via PEC o è un privato.'])
            ->add('pec', T\EmailType::class, ['label' => 'PEC', 'required' => false])
            ->add('email', T\EmailType::class, ['label' => 'Email', 'required' => false])
            ->add('phone', T\TextType::class, ['label' => 'Telefono', 'required' => false])
            ->add('contactName', T\TextType::class, ['label' => 'Referente', 'required' => false])
            ->add('paymentDays', T\IntegerType::class, ['label' => 'Pagamento a giorni', 'required' => false, 'help' => 'Vuoto = valore predefinito dell\'azienda.'])
            ->add('splitPayment', T\CheckboxType::class, ['label' => 'Scissione dei pagamenti (split payment)', 'required' => false])
            ->add('notes', T\TextareaType::class, ['label' => 'Note interne', 'required' => false, 'attr' => ['rows' => 3]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Customer::class]);
    }
}
