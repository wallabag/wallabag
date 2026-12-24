<?php

namespace Wallabag\Form\Type\Api;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;

class ClientType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'developer.client.form.name_label',
            ])
            ->add('redirect_uris', UrlType::class, [
                'required' => false,
                'label' => 'developer.client.form.redirect_uris_label',
                'default_protocol' => null,
            ])
            ->add('save', SubmitType::class, [
                'label' => 'developer.client.form.save_label',
            ])
        ;
    }

    public function getBlockPrefix(): string
    {
        return 'client';
    }
}
