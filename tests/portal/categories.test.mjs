// Form of the categories (portal/modules/categoriesModule.js)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createCategoriesModule, newCategoryColor } from '../../portal/modules/categoriesModule.js';

const CATEGORIES = [
    { id: 0, name: 'Non catégorisé', parent_category: 0, type: 'DEBIT', color: '#9e9e9e' },
    { id: 1, name: 'Alimentation', parent_category: 0, type: 'DEBIT', color: 'green' },
    { id: 6, name: 'Épargne', parent_category: 0, type: 'HORS-BUDGET', color: 'purple' },
    { id: 7, name: 'Sans couleur', parent_category: 0, type: 'DEBIT', color: '' },
    { id: 8, name: 'Courses', parent_category: 1, type: 'DEBIT', color: 'orange', icon: 'cart' },
];

/** A categories module bound to a fake component */
function categoriesContext() {
    const module = createCategoriesModule(() => ({}));
    const context = { ...module.data(), categories: CATEGORIES.map(c => ({ ...c })), $nextTick() {} };
    Object.assign(context, module.methods);
    return context;
}

test('newCategoryColor: the color of the parent, else the default one (#593)', () => {
    assert.equal(newCategoryColor(CATEGORIES, 1), 'green');
    assert.equal(newCategoryColor(CATEGORIES, '6'), 'purple');
    assert.equal(newCategoryColor(CATEGORIES, 0), 'blue');
    assert.equal(newCategoryColor(CATEGORIES, 7), 'blue');
    assert.equal(newCategoryColor(CATEGORIES, 99), 'blue');
});

test('a sub-category added from its parent takes its color', () => {
    const context = categoriesContext();
    context.openSubcategoryModal(CATEGORIES[2]);
    assert.deepEqual([context.categoryForm.parent_category, context.categoryForm.type, context.categoryForm.color], [6, 'HORS-BUDGET', 'purple']);
});

test('the color follows the parent chosen, until a color is picked by hand', () => {
    const context = categoriesContext();
    context.openCategoryModal();
    assert.equal(context.categoryForm.color, 'blue');

    context.categoryForm.parent_category = 1;
    context.followParentColor();
    assert.equal(context.categoryForm.color, 'green');
    // Back to the top level: the default color
    context.categoryForm.parent_category = 0;
    context.followParentColor();
    assert.equal(context.categoryForm.color, 'blue');

    context.pickCategoryColor('pink');
    context.categoryForm.parent_category = 6;
    context.followParentColor();
    assert.equal(context.categoryForm.color, 'pink');

    // A new form follows the parent again
    context.openSubcategoryModal(CATEGORIES[1]);
    assert.equal(context.categoryForm.color, 'green');
});

test('a category modified keeps its color when its parent changes', () => {
    const context = categoriesContext();
    context.openCategoryModal(CATEGORIES[4]);
    context.categoryForm.parent_category = 6;
    context.followParentColor();
    assert.equal(context.categoryForm.color, 'orange');
});
