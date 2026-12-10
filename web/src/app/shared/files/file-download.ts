// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { DEMO_REFUSED } from '../demo/demo-refused-interceptor';
import { Feedback } from '../feedback/feedback';
import { sayRefusal } from '../form/refusal-words';
import { ExportApi, type ExportRefused } from '../list/export-api';
import { StepUp } from '../step-up/step-up';
import { FileSaver } from './save-file';

/**
 * A file of the API the page fetches and saves itself, never a link the browser follows: a link that fails shows the
 * API's own error page in place of the screen, while a fetched file's failure is said in the page. The proof of who is
 * at the screen is asked when the API waits for it, then the file is fetched again; a refusal is said in its own words,
 * anything else as a file that could not be prepared, unless an interceptor said it already.
 * A list's file is asked for first and made by the worker; the proof may be asked at either step.
 */
@Injectable({ providedIn: 'root' })
export class FileDownload {
  private readonly api = inject(ExportApi);
  private readonly stepUp = inject(StepUp);
  private readonly feedback = inject(Feedback);
  private readonly saver = inject(FileSaver);
  private readonly translate = inject(TranslateService);

  /** Whether the file was saved under `name`; when it was not, the person has been told why, or chose not to prove. */
  async save(address: string, name: string): Promise<boolean> {
    // Any other file is fetched at once, in the same turn as the press.
    const made = this.api.listFile(address)
      ? await this.proving(() => this.api.made(address))
      : { made: address };
    if (made === null) return false;
    if (typeof made !== 'object' || !('made' in made)) return this.failed(made);
    const file = await this.proving(() => this.api.file(made.made));
    if (file === null) return false;
    if (file instanceof Blob) {
      this.saver.save(file, name);

      return true;
    }

    return this.failed(file);
  }

  /** The answer, asked again once the person proved who they are when the API waited for it; null when they chose not to. */
  private async proving<T>(ask: () => Promise<T | 'step_up'>): Promise<T | 'step_up' | null> {
    const answer = await ask();
    if (answer !== 'step_up') return answer;
    if (!(await this.stepUp.request('step_up.intro_export'))) return null;

    return ask();
  }

  private failed(
    answer: 'step_up' | typeof DEMO_REFUSED | 'said' | ExportRefused | 'failed',
  ): false {
    if (typeof answer === 'object') sayRefusal(this.feedback, this.translate, answer.refusals[0]);
    else if (answer !== DEMO_REFUSED && answer !== 'said') this.feedback.failure('export.failed');

    return false;
  }
}
