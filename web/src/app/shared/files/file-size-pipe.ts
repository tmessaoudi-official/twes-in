// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Pipe, type PipeTransform } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { FormatFacade } from '../i18n/format-facade';
import { sizeText } from '../form/file-limits';

/**
 * `{{ attachment.size | fileSize }}`: a file's size in the language's unit (« 240 Ko », « 1,5 Mo »), as the zone that
 * takes a file says its limit. Impure like the other formats, so a change of language writes it again.
 */
@Pipe({ name: 'fileSize', pure: false })
export class FileSizePipe implements PipeTransform {
  private readonly translate = inject(TranslateService);
  private readonly format = inject(FormatFacade);

  transform(bytes: number): string {
    return sizeText(this.translate, bytes, (value) => this.format.decimal(value));
  }
}
