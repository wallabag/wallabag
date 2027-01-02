<?php

namespace Wallabag\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

class OpmlImportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'import.form.file_label',
                'required' => true,
                'attr' => [
                    'accept' => '.opml,.xml,text/xml,application/xml',
                ],
            ])
            ->add('automatic', CheckboxType::class, [
                'label' => 'feeds.label.automatic',
                'required' => false,
            ])
            ->add('save', SubmitType::class, [
                'label' => 'feeds.import.submit',
            ])
        ;
    }

    public function getBlockPrefix(): string
    {
        return 'opml_import';
    }
}
