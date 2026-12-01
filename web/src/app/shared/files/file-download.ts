// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { DEMO_REFUSED } from '../demo/demo-refused-interceptor';
import { Feedback } from '../feedback/feedback';
import { sayRefusal } from '../form/refusal-words';
import { ExportApi } from '../list/export-api';
import { StepUp } from '../step-up/step-up';
import { FileSaver } from './save-file';

/**
 * A file of the API the page fetches and saves itself, never a link the browser follows: a link that fails shows the
 * API's own error page in place of the screen, while a fetched file's failure is said in the page. The proof of who is
 * at the screen is asked when the API waits for it, then the file is fetched again; a refusal is said in its own words,
 * anything else as a file that could not be prepared, unless an interceptor said it already.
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
    let file = await this.api.file(address);
    if (file === 'step_up') {
      if (!(await this.stepUp.request('step_up.intro_export'))) return false;
      file = await this.api.file(address);
    }
    if (file instanceof Blob) {
      this.saver.save(file, name);

      return true;
    }
    if (typeof file === 'object') sayRefusal(this.feedback, this.translate, file.refusals[0]);
    else if (file !== DEMO_REFUSED && file !== 'said') this.feedback.failure('export.failed');

    return false;
  }
}
