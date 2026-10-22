<?php

namespace App\Modules\Customers\Claim;

/**
 * P-422. The class of one phone-key group (a `phone_key` shared by several `clients` rows),
 * and the claim rule that follows from it. Every group falls into exactly one class: the
 * analyzer assigns them in the order of `cases()`, first match wins.
 *
 * The rule is stated in words and is a recommendation to the owner (ADR 0036); no code
 * applies it. `Disposition` says how much of the history the number alone may hand over.
 */
enum PhoneGroupClass: string
{
    case StaffNumber = 'staff_number';
    case NoHistory = 'no_history';
    case OneHolder = 'one_holder';
    case SamePerson = 'same_person';
    case SamePersonVariant = 'same_person_variant';
    case Household = 'household';
    case DifferentPeople = 'different_people';

    public function label(): string
    {
        return match ($this) {
            self::StaffNumber => 'номер персоналу: у групі є рядок адміна',
            self::NoHistory => 'жоден рядок не має замовлень',
            self::OneHolder => 'замовлення має лише один рядок із групи',
            self::SamePerson => 'усі рядки із замовленнями мають те саме імʼя',
            self::SamePersonVariant => 'імʼя записане по-різному (коротше/довше або описка)',
            self::Household => 'імена мають спільну частину, але не збігаються',
            self::DifferentPeople => 'імена без спільної частини',
        };
    }

    public function disposition(): string
    {
        return match ($this) {
            self::StaffNumber, self::DifferentPeople => 'manager',
            self::NoHistory => 'nothing',
            self::OneHolder, self::SamePerson => 'all',
            self::SamePersonVariant, self::Household => 'second',
        };
    }

    public function rule(): string
    {
        return match ($this) {
            self::StaffNumber => 'Номер нічого не віддає. Заявка йде менеджеру. Рядок адміна не привласнюється нікому; '
                .'інші рядки групи забирає той, чия пошта на рядку збігається з поштою реєстрації, решту вирішує менеджер.',
            self::NoHistory => 'Нічого віддавати: у групі немає замовлень. Реєстрація проходить, історія порожня.',
            self::OneHolder => 'Віддати замовлення єдиного рядка з історією, коли номер доведено; рядки без замовлень нічого не забирають.',
            self::SamePerson => 'Віддати все, що знайшлося за номером, коли номер доведено: імʼя в усіх рядків те саме, '
                .'чужої історії тут немає.',
            self::SamePersonVariant => 'Віддати, але спитати друге: заявник називає імʼя, і воно мусить збігтися (за тим самим '
                .'співвідношенням: коротше/довше або описка) з імʼям рядка. Віддається історія рядків, імена яких збіглися; решта менеджеру.',
            self::Household => 'Віддати, але спитати друге: заявник називає імʼя, і віддаються лише рядки з тим самим '
                .'імʼям (або з поштою, що збігається з реєстраційною). Рядки з іншим імʼям не віддаються: це інша людина '
                .'на спільному номері, найімовірніше родина.',
            self::DifferentPeople => 'Не віддавати за номером нічого й послати до менеджера. Менеджер віддає замовлення за '
                .'фактом із самого замовлення (товар і дати, номер замовлення) і лише ті, які заявник назвав.',
        };
    }
}
