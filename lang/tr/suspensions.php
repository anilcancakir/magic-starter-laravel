<?php

return [

    /*
     * Account suspensions. `label` is what staff choose from and `message` the sentence the suspended
     * person is given. `suspended` answers for a reason the app's enum no longer has.
     */
    'suspended' => 'Hesabınız askıya alındı.',

    'reasons' => [
        'spam' => [
            'label' => 'İstenmeyen içerik',
            'message' => 'Hesabınız istenmeyen içerik gönderdiği için askıya alındı.',
        ],
        'abuse' => [
            'label' => 'Taciz',
            'message' => 'Hesabınız başkalarına yönelik kötü davranış nedeniyle askıya alındı.',
        ],
        'impersonation' => [
            'label' => 'Kimliğe bürünme',
            'message' => 'Hesabınız kendini başkası gibi gösterdiği için askıya alındı.',
        ],
        'security' => [
            'label' => 'Güvenlik',
            'message' => 'Hesabınızda olağan dışı bir hareket gördük, korumak için askıya aldık.',
        ],
        'other' => [
            'label' => 'Diğer',
            'message' => 'Hesabınız kurallarımıza uymadığı için askıya alındı.',
        ],
    ],

    'refusals' => [
        'own_account' => 'Kendi hesabınızı askıya alamazsınız.',
        'own_lift' => 'Kendi hesabınızın askısını kaldıramazsınız.',
    ],

];
