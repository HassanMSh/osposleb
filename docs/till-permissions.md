# Till permissions

The Sales permissions include four extra tick boxes:

- **Return Items:** process returns.
- **Return No Receipt:** return an item without scanning its receipt. It also needs **Return Items**.
- **Give Discount:** change discounts on the till.
- **Unlimited Discount:** exceed the maximum discount configured in Settings > General. The employee still needs **Give Discount** to change a discount.

Current staff who already have Sales keep the existing return and discount permissions after the update. New employees receive none of these till-specific permissions until an administrator selects what they need. **Unlimited Discount** is granted to nobody automatically; an administrator must select it for each exception.

A return with the receipt uses the price and discount of the sale and is limited to what is left on it. See [Returns](returns.md).

## Employees permission

An administrator can give or remove the Employees permission for any user.
An employee with Employees can add users, edit their permissions, and reset their passwords.
For a non-administrator, Office menu access follows the Employees permission.
They cannot edit, delete, or reset the password of an administrator.
They can give any other permission, also to themselves.
Only an administrator can give or remove Employees.
Settings, Taxes, and Attributes stay with the existing administrator account, and the form does not offer them for other users.
If the only administrator loses the password, nobody can reset it from the Employees page, so keep it in a safe place.
