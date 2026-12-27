<?php

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type as T;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class UserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $b, array $options): void
    {
        $new = $options['is_new'];
        $b
            ->add('name', T\TextType::class, ['label' => 'Nome', 'empty_data' => ''])
            ->add('email', T\EmailType::class, ['label' => 'Email', 'empty_data' => ''])
            ->add('plainPassword', T\PasswordType::class, [
                'label' => $new ? 'Password' : 'Nuova password',
                'mapped' => false,
                'required' => $new,
                'help' => $new ? 'Almeno 10 caratteri.' : 'Lascia vuoto per non cambiarla.',
                'attr' => ['autocomplete' => 'new-password'],
                'constraints' => array_merge(
                    $new ? [new Assert\NotBlank()] : [],
                    [new Assert\Length(min: 10, max: 200, minMessage: 'La password deve avere almeno 10 caratteri.')],
                ),
            ])
            ->add('active', T\CheckboxType::class, ['label' => 'Utente attivo', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'is_new' => false]);
    }
}
