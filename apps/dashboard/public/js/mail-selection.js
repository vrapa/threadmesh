for (const form of document.querySelectorAll('[data-mail-selection]')) {
    const allLabel = form.querySelector('[data-selection-all]');
    const all = allLabel.querySelector('input');
    const count = form.querySelector('[data-selection-count]');
    const choices = [...form.querySelectorAll('input[name="ids[]"]')];
    const confirmation = document.createElement('input');
    confirmation.type = 'hidden';
    confirmation.name = 'confirmed';
    confirmation.value = '1';
    form.append(confirmation);
    allLabel.hidden = choices.length === 0;

    const update = () => {
        const selected = choices.filter(choice => choice.checked).length;
        count.textContent = selected ? 'Vybráno: ' + selected : '';
        all.checked = selected > 0 && selected === choices.length;
        all.indeterminate = selected > 0 && selected < choices.length;
        form.querySelector('button[type="submit"]').disabled = selected === 0;
        return selected;
    };
    all.addEventListener('change', () => {
        for (const choice of choices) {
            choice.checked = all.checked;
        }
        update();
    });
    form.addEventListener('change', update);
    form.addEventListener('submit', event => {
        const selected = update();
        if (!selected || !window.confirm('Přesunout vybrané zprávy do koše? Počet: ' + selected)) {
            event.preventDefault();
        }
    });
    update();
}
