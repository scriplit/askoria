(() => {
    const forms = document.querySelectorAll('.askoria-form');

    forms.forEach((form) => {
        const savedAnswers = JSON.parse(form.dataset.askoriaAnswers || '{}');
        const confirmation = form.querySelector('[name="confirmation"]');
        if (confirmation) {
            const validationMessage = confirmation.dataset.askoriaValidationMessage || '';
            const updateConfirmationValidity = () => {
                confirmation.setCustomValidity(confirmation.checked ? '' : validationMessage);
            };

            confirmation.addEventListener('change', updateConfirmationValidity);
            updateConfirmationValidity();
        }

        const getAnswer = (questionKey) => {
            const source = Array.from(form.querySelectorAll('[data-askoria-question-key]'))
                .find((element) => element.dataset.askoriaQuestionKey === questionKey);
            if (!source) {
                return savedAnswers[questionKey];
            }
            if (source.hidden) {
                return undefined;
            }

            const checked = source.querySelector('input[type="radio"]:checked');
            return checked ? checked.value : savedAnswers[questionKey];
        };

        const refreshConditions = () => {
            form.querySelectorAll('[data-askoria-condition-question]').forEach((target) => {
                const sourceValue = getAnswer(target.dataset.askoriaConditionQuestion);
                const visible = sourceValue === target.dataset.askoriaConditionEquals;
                target.hidden = !visible;
                target.querySelectorAll('input, textarea, select').forEach((control) => {
                    control.disabled = !visible;
                });
            });
        };

        form.addEventListener('change', refreshConditions);
        form.addEventListener('input', refreshConditions);
        refreshConditions();
    });
})();
