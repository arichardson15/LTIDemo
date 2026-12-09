import { Component, input, output } from '@angular/core';
import { ReactiveFormsModule } from '@angular/forms';
import { AssessmentQuestionType } from './assessment.types';
import { createOptionForm, QuestionForm } from './assessment-form';

@Component({
  selector: 'app-question-editor',
  imports: [ReactiveFormsModule],
  templateUrl: './question-editor.html',
  styleUrl: './question-editor.scss',
})
export class QuestionEditorComponent {
  readonly question = input.required<QuestionForm>();
  readonly index = input.required<number>();
  readonly readOnly = input(false);
  readonly remove = output<number>();
  readonly move = output<{ index: number; offset: -1 | 1 }>();

  onTypeChanged(): void {
    const options = this.question().controls.options;

    if (this.question().controls.type.value === 'free_text') {
      options.clear();
    } else if (options.length === 0) {
      options.push(createOptionForm({ option_text: '', position: 1, is_correct: false }));
      options.push(createOptionForm({ option_text: '', position: 2, is_correct: false }));
    }
  }

  addOption(): void {
    const options = this.question().controls.options;
    options.push(
      createOptionForm({ option_text: '', position: options.length + 1, is_correct: false }),
    );
  }

  removeOption(index: number): void {
    this.question().controls.options.removeAt(index);
    this.updateOptionPositions();
  }

  setCorrectOption(index: number, event: Event): void {
    if (!(event.target instanceof HTMLInputElement)) {
      return;
    }

    const checked = event.target.checked;
    const options = this.question().controls.options;

    if (checked) {
      options.controls.forEach((option, optionIndex) => {
        option.controls.is_correct.setValue(optionIndex === index);
      });
    } else {
      options.at(index).controls.is_correct.setValue(false);
    }
  }

  moveQuestion(offset: -1 | 1): void {
    this.move.emit({ index: this.index(), offset });
  }

  removeQuestion(): void {
    this.remove.emit(this.index());
  }

  isMultipleChoice(type: AssessmentQuestionType): boolean {
    return type === 'multiple_choice';
  }

  private updateOptionPositions(): void {
    this.question().controls.options.controls.forEach((option, index) => {
      option.controls.position.setValue(index + 1);
    });
  }
}
