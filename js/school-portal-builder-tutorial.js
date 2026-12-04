(() => {
    // Crop and target rectangles are in pixels on the 1920 × 928 manual screenshots.
    const tours = {
        calendar: {
            name: 'School Calendar Builder', seenKey: 'edu_cal_tour_seen',
            steps: [
                {
                    title: 'Check your school and level',
                    instruction: 'On Cover Page, check the registered school name and calendar level. Upload the school logo if needed and confirm the school year below.',
                    crop: [550, 280, 420, 185], targets: [[582, 299, 309, 64], [582, 382, 309, 63]], arrowFromRight: true,
                },
                {
                    title: 'Prepare the letters',
                    instruction: 'Use Save & Continue to reach the Transmittal Letter and Letter of Intent. Load the appropriate signatories. The transmittal lists supporting documents after they are uploaded.',
                    crop: [314, 182, 335, 223], targets: [[339, 256, 210, 30], [339, 339, 210, 30]], arrowFromRight: true,
                },
                {
                    title: 'Set class dates and mark the calendar',
                    instruction: 'Open Calendar Picker. Set the first and last day of classes, choose a category, and mark your dates. Select Save & Apply to update the current level.',
                    crop: [322, 571, 420, 177], targets: [[338, 681, 211, 42]],
                },
                {
                    title: 'Review totals and attach supporting files',
                    instruction: 'Review the school-day total for each included level in Summary. On Checklist, upload the supporting files requested by the SDO. The letter updates automatically.',
                    crop: [322, 368, 410, 220], targets: [[339, 423, 210, 29], [339, 464, 210, 29]], arrowFromRight: true,
                },
                {
                    title: 'Save your progress and submit',
                    instruction: 'Use Save & Continue through Monthly Detail. When the calendar is ready, choose Final Submit under Actions. You can also download a PDF from the toolbar.',
                    crop: [322, 571, 420, 177], targets: [[338, 632, 211, 41]],
                },
            ],
        },
        tuition: {
            name: 'Tuition Fee Builder', seenKey: 'edu_tf_tour_seen',
            steps: [
                {
                    title: 'Choose a submission type',
                    instruction: 'Choose With Increase if you are proposing higher fees, or No Increase if you are keeping existing fees.',
                    crop: [548, 110, 412, 415], targets: [[580, 148, 151, 354], [742, 148, 151, 354]],
                },
                {
                    title: 'Select the covered levels',
                    instruction: 'Check the levels covered by this submission, then select Continue to School Info to review the school details and signatories.',
                    crop: [548, 508, 412, 254], targets: [[579, 575, 316, 106], [580, 686, 313, 38]],
                },
                {
                    title: 'Enter and compare fees',
                    instruction: 'Enter tuition and other fees by grade level in Breakdown of Fees. Open Comparative Schedule to review the amounts by school year.',
                    crop: [322, 227, 390, 175], targets: [[339, 296, 210, 34], [339, 341, 210, 44]], arrowFromRight: true,
                },
                {
                    title: 'Review, save, and submit',
                    instruction: 'Check the figures in Review. Use Save Draft to return later or Final Submit when all required information is complete.',
                    crop: [322, 384, 420, 220], targets: [[338, 486, 211, 41], [338, 538, 211, 41]], arrowFromRight: true,
                },
            ],
        },
        permit: {
            name: 'School Permit Application Builder',
            steps: [
                {
                    title: 'Choose the application type and school year',
                    instruction: 'Confirm the school and program details. Choose the application type and school year, then select Next to open the requirements checklist.',
                    crop: [615, 304, 642, 157], targets: [[647, 356, 583, 76]],
                },
                {
                    title: 'Read the requirements checklist',
                    instruction: 'Review the requirements. For an existing school, select any records that are new, changed, or still to be filed. You’ll attach the applicable files in the next step.',
                    crop: [325, 78, 500, 234], targets: [[340, 141, 208, 47]],
                },
                {
                    title: 'Attach your supporting files',
                    instruction: 'In Multiple Files, upload beside the matching requirement. Use Preview, Replace, Remove, or Move to correct an attachment. In One Combined File, confirm the requirements included in the file after selecting it.',
                    crop: [325, 78, 500, 234], targets: [[340, 195, 208, 47]],
                },
                {
                    title: 'Review the application before submitting',
                    instruction: 'In Review, compare each requirement with its filename or Missing status. Use Back to correct an assignment, or choose Submit to SDO when ready.',
                    crop: [325, 78, 500, 234], targets: [[340, 249, 208, 47]],
                },
            ],
        },
    };

    window.openBuilderTutorial = function (builder) {
        const tour = tours[builder];
        if (!tour || document.getElementById('builderTutorialDialog')) return;

        const opener = document.activeElement;
        const dialog = document.createElement('dialog');
        dialog.id = 'builderTutorialDialog';
        dialog.className = 'builder-tutorial';
        dialog.setAttribute('aria-labelledby', 'builderTutorialTitle');
        dialog.setAttribute('aria-describedby', 'builderTutorialInstruction');
        dialog.innerHTML = `
            <header class="builder-tutorial-header">
                <p data-builder-name></p>
                <button type="button" class="builder-tutorial-close" aria-label="Close tutorial">×</button>
            </header>
            <div class="builder-tutorial-content" aria-live="polite">
                <h2 id="builderTutorialTitle"></h2>
                <p id="builderTutorialInstruction"></p>
                <figure class="builder-tutorial-example">
                    <div class="builder-tutorial-crop" aria-hidden="true"><img alt=""></div>
                    <figcaption>Sample builder screen</figcaption>
                </figure>
            </div>
            <footer class="builder-tutorial-footer">
                <button type="button" class="builder-tutorial-back"></button>
                <span class="builder-tutorial-count" aria-live="polite"></span>
                <button type="button" class="builder-tutorial-next" autofocus></button>
            </footer>`;

        const crop = dialog.querySelector('.builder-tutorial-crop');
        const screenshot = crop.querySelector('img');
        screenshot.src = `images/manual-school-portal-${builder}.png`;
        const back = dialog.querySelector('.builder-tutorial-back');
        const next = dialog.querySelector('.builder-tutorial-next');
        dialog.querySelector('[data-builder-name]').textContent = tour.name;
        let index = 0;

        function renderStep() {
            const step = tour.steps[index];
            const [left, top, width, height] = step.crop;
            const percent = (value, total) => `${100 * value / total}%`;
            dialog.querySelector('#builderTutorialTitle').textContent = step.title;
            dialog.querySelector('#builderTutorialInstruction').textContent = step.instruction;
            dialog.querySelector('.builder-tutorial-count').textContent = `Step ${index + 1} of ${tour.steps.length}`;
            back.textContent = index === 0 ? 'Skip tutorial' : 'Back';
            next.textContent = index === tour.steps.length - 1 ? 'Done' : 'Next →';

            crop.style.aspectRatio = `${width} / ${height}`;
            crop.style.maxWidth = `${Math.min(width, 680)}px`;
            screenshot.style.width = percent(1920, width);
            screenshot.style.left = percent(-left, width);
            screenshot.style.top = percent(-top, height);
            crop.querySelectorAll('.builder-tutorial-target').forEach(marker => marker.remove());
            for (const [x, y, w, h] of step.targets) {
                const marker = document.createElement('span');
                marker.className = step.arrowFromRight ? 'builder-tutorial-target arrow-from-right' : 'builder-tutorial-target';
                marker.style.left = percent(x - left, width);
                marker.style.top = percent(y - top, height);
                marker.style.width = percent(w, width);
                marker.style.height = percent(h, height);
                crop.append(marker);
            }
            dialog.querySelector('.builder-tutorial-content').scrollTop = 0;
        }

        dialog.querySelector('.builder-tutorial-close').onclick = () => dialog.close();
        back.onclick = () => {
            if (index === 0) dialog.close();
            else { index--; renderStep(); }
        };
        next.onclick = () => {
            if (index === tour.steps.length - 1) dialog.close();
            else { index++; renderStep(); }
        };
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (opener instanceof HTMLElement && opener.getClientRects().length) opener.focus();
            if (tour.seenKey) localStorage.setItem(tour.seenKey, '1');
        });
        document.body.append(dialog);
        renderStep();
        dialog.showModal();
    };
})();
