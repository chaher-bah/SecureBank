<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

class CustomerPhotoType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('photo', FileType::class, [
            'label'    => 'Profile photo',
            'mapped'   => false,          // not directly bound to an entity property
            'required' => true,
            'attr'     => ['accept' => 'image/jpeg,image/png,image/webp'],
            'constraints' => [
                new Assert\NotBlank(message: 'Choose a photo to upload.'),
                new Assert\Image(
                    maxSize: '2M',
                    mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
                    mimeTypesMessage: 'Please upload a JPG, PNG or WebP image (max 2 MB).',
                ),
            ],
        ]);
    }
}
